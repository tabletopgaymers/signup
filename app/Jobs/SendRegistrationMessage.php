<?php

namespace App\Jobs;

use App\Actions\RegistrationLifecycle;
use App\Jobs\Middleware\ProtectRegistrationFailure;
use App\Models\Registration;
use App\Models\RegistrationMessage;
use App\Models\RegistrationMessageAttempt;
use App\Models\RegistrationResponse;
use App\Services\HeroClient;
use App\Services\HeroResult;
use App\Services\RegistrationMail;
use App\Support\HeroLink;
use App\Support\RegistrationConfirmation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

class SendRegistrationMessage implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [new ProtectRegistrationFailure];
    }

    public int $timeout = 30;

    public int $tries = 5;

    public int $backoff = 45;

    public function __construct(public int $responseId)
    {
        $this->onConnection('database')->onQueue('registration-responses')->beforeCommit();
    }

    /** The deadline and provider results wake the same decision. Queue only the internal response ID. */
    public static function wake(int $id, ?CarbonImmutable $when = null): void
    {
        if (! RegistrationMail::enrolled()) {
            return;
        }
        $queue = Queue::connection('database');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection() || ! DB::transactionLevel()) {
            throw new LogicException('Registration messages require the registration database transaction.');
        }

        $job = new self($id);
        if ($when) {
            $job->delay($when->ceilSecond());
        }
        Bus::dispatch($job);
    }

    public function handle(HeroClient $client, RegistrationMail $mail): void
    {
        if (! RegistrationMail::enabled()) {
            return;
        }

        $decision = DB::transaction(fn () => $this->decide(), attempts: 3);
        if (isset($decision['check'])) {
            $result = $client->linkStatus($decision['work']);
            $decision = DB::transaction(fn () => $this->decide($decision, $result), attempts: 3);
        }
        if (! isset($decision['attempt'])) {
            return;
        }

        $attempt = $decision['attempt'];
        $result = $mail->handoff($decision['work'], $decision['recipient'], $decision['subject'],
            $decision['html'], $attempt->correlation_id, $decision['expiry']);
        DB::transaction(fn () => $this->finish($attempt, $result['outcome'], $result['delay'] ?? 0), attempts: 3);
    }

    /** Lock response first on every path. No lookup or SMTP call runs under this lock. */
    private function decide(?array $probe = null, ?HeroResult $status = null): ?array
    {
        $work = RegistrationResponse::lockForUpdate()->find($this->responseId);
        if (! $work || $work->origin !== app()->environment()) {
            return null;
        }
        $message = RegistrationMessage::where('response_id', $work->id)->where('kind', 'receipt')->lockForUpdate()->first();
        if (! $message) {
            return null;
        }
        $registration = Registration::findOrFail($work->registration_id);
        $recipient = $registration->email;
        RegistrationLifecycle::holdInvalidRecipient($work, $message, $recipient);
        if (! RegistrationMail::permits($work, $recipient) || ($work->hero_payload['email_address'] ?? null) !== $recipient) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $deadline = $registration->accepted_at->addMinutes(5);
        $hero = $work->hero_state === 'complete' ? $work->hero_result : null;
        $personal = in_array($hero['hero_status'] ?? null, ['invitation_ready', 'registration_required'], true);
        $followUp = $message->state === 'accepted';
        if ($followUp) {
            if (! $message->fallback || ! $personal || $message->link_held) {
                RegistrationLifecycle::settle($work);
                return null;
            }
            // Carry status throttling across the fallback boundary. No second confirmation.
            $message = RegistrationMessage::firstOrCreate(['response_id' => $work->id, 'kind' => 'follow_up'], [
                'state' => 'waiting', 'check_after' => $message->check_after, 'checks' => $message->checks,
            ]);
        } elseif ($now < $deadline && (! $hero || $work->newsletter_outcome === 'waiting')) {
            return null;
        }

        if ($message->state === 'sending') {
            // A crash after transport acceptance looks identical to one just before handoff.
            if ($message->claim_until <= $now) {
                $message->attempts()->where('outcome', 'sending')->update(['outcome' => 'uncertain']);
                $message->forceFill(['state' => 'uncertain', 'claim_until' => null])->save();
            } else {
                $this->release($message->claim_until->ceilSecond());
            }

            return null;
        }
        if ($message->due_at > $now || ! in_array($message->state, ['waiting', 'checking'], true)) {
            return null;
        }

        if ($probe !== null) {
            if ($message->state !== 'checking' || $message->id !== $probe['check'] || $message->checks !== $probe['checks']
                || $message->claim_until <= $now || $hero !== $probe['work']->hero_result) {
                return null;
            }
            $message->state = 'waiting';
            $message->claim_until = null;
        } elseif ($message->state === 'checking' && $message->claim_until > $now) {
            $this->release($message->claim_until->ceilSecond());

            return null;
        }

        $usable = false;
        if ($personal) {
            $valid = HeroLink::matches($hero, $work->hero_target) && $hero['next_step_expires_at'] > $now->toISOString();
            if (! $valid || ($message->check_after && $now >= $work->hero_deadline)) {
                $message->link_held = true;
            } elseif ($status !== null) {
                $usable = $status->data()['usable'] ?? false;
                if ($status->error?->retryable()) {
                    $delay = max($status->retryAfter ?? 0, min(900, 15 << min(6, $message->checks - 1)));
                    if ($delay < 86400 && $now->addSeconds($delay) < $work->hero_deadline
                        && $now->addSeconds($delay)->toISOString() < $hero['next_step_expires_at']) {
                        $message->check_after = $now->addSeconds($delay);
                        self::wake($work->id, $message->check_after);
                    } else {
                        $message->link_held = true;
                    }
                } elseif (! $usable) {
                    $message->link_held = true;
                } else {
                    $message->check_after = null;
                }
            } elseif (! $message->link_held && $message->check_after <= $now) {
                $message->state = 'checking';
                $message->checks++;
                $message->claim_until = $now->addSeconds(15);
                $message->save();

                return ['work' => $work, 'check' => $message->id, 'checks' => $message->checks];
            }
            if (! $usable && ($followUp || $now < $deadline)) {
                if ($followUp && $message->link_held) {
                    $message->state = 'held';
                }
                $message->save();
                RegistrationLifecycle::settle($work);

                return null;
            }
        }

        $registration->setRelation('response', $work);
        $newsletter = $followUp ? null : $registration->newsletterInstruction();
        $subject = $followUp ? RegistrationConfirmation::FOLLOW_UP_SUBJECT : RegistrationConfirmation::SUBJECT;
        $html = RegistrationConfirmation::body($work, $newsletter, $hero, $usable, $followUp);
        $message->fallback = ! $hero || ($personal && ! $usable);
        $message->state = 'sending';
        $message->claim_until = $now->addSeconds(45);
        $message->due_at = null;
        $message->save();
        $attempt = $message->attempts()->create([
            'correlation_id' => (string) Str::uuid(), 'started_at' => $now, 'outcome' => 'sending',
        ]);

        $expiry = $usable ? $hero['next_step_expires_at'] : null;

        return compact('work', 'recipient', 'subject', 'html', 'attempt', 'expiry');
    }

    private function finish(RegistrationMessageAttempt $attempt, string $outcome, int $minimumDelay): void
    {
        $work = RegistrationResponse::lockForUpdate()->findOrFail($this->responseId);
        $message = RegistrationMessage::lockForUpdate()->findOrFail($attempt->message_id);
        if ($message->state !== 'sending' || $attempt->refresh()->outcome !== 'sending') {
            return;
        }
        $attempt->update(['outcome' => $outcome]);
        $message->claim_until = null;
        $message->state = $outcome;
        $now = CarbonImmutable::now('UTC');
        if ($outcome === 'accepted') {
            $message->accepted_at = $now;
            if ($message->fallback && ! $message->link_held && $work->hero_state === 'complete') {
                self::wake($work->id);
            }
        } elseif ($outcome === 'temporary') {
            $delay = $message->attempts()->where('resolution', 'retry')->exists()
                ? null : ([1 => 15, 2 => 30, 3 => 60][$message->attempts()->count()] ?? null);
            // A database job cannot represent a timestamp beyond unsigned INT. Never shorten Retry-After.
            $delay = $delay && $minimumDelay < 4294967295 - $now->timestamp ? max($delay, $minimumDelay) : null;
            $message->state = $delay ? 'waiting' : 'held';
            if ($delay) {
                $message->due_at = $now->addSeconds($delay);
                self::wake($work->id, $message->due_at);
            }
        }
        $message->save();
        RegistrationLifecycle::settle($work);
    }
}
