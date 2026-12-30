<?php

namespace App\Jobs;

use App\Jobs\Middleware\ProtectRegistrationFailure;
use App\Models\Registration;
use App\Models\RegistrationResponse;
use App\Services\HeroClient;
use App\Services\HeroResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;

class ResolveHeroRegistration implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [new ProtectRegistrationFailure];
    }

    public int $timeout = 15;

    // Configuration deferrals consume queue reservations, not exceptions or Hero attempts.
    public int $tries = 0;

    public int $maxExceptions = 5;

    public int $backoff = 30;

    public function __construct(public int $responseId)
    {
        $this->onConnection('database')->onQueue('registration-responses')->beforeCommit();
    }

    /** Insert the ID alongside registration or a state transition, even when the default queue is sync. */
    public static function enqueue(RegistrationResponse $work, ?CarbonImmutable $due = null): void
    {
        if (! RegistrationResponse::workEnabled() || ! in_array($work->hero_state, ['pending', 'waiting'], true)
            || ! app(HeroClient::class)->matchesTarget($work)) {
            return;
        }

        $queue = Queue::connection('database');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== $work->getConnection()
            || ! $work->getConnection()->transactionLevel()) {
            throw new LogicException('Hero work requires the registration database transaction.');
        }

        $job = new self($work->id);
        if ($due !== null) {
            $job->delay($due->ceilSecond());
        }
        Bus::dispatch($job);
    }

    /** Serialize the officer decision with the worker and commit the audit and queue row together. */
    public function retry(int $officerId): bool
    {
        $item = RegistrationResponse::find($this->responseId);
        if (! $item?->retryAvailable()) {
            return false;
        }
        $email = Registration::whereKey($item->registration_id)->value('email_key');

        return DB::transaction(function () use ($item, $email, $officerId) {
            $pair = $this->unresolved($item, $email);
            $work = $pair->first();
            if (! $item->is($work) || ! $work->retryAvailable()
                || $pair->whereKeyNot($work->id)->where('hero_attempts', '>', 0)->first()) {
                return false;
            }

            $work->forceFill([
                'hero_state' => 'pending', 'hero_retry_by' => $officerId,
                'hero_retry_at' => now('UTC'), 'hero_retry_outcome' => 'queued',
            ])->save();
            self::enqueue($work);

            return true;
        }, attempts: 3);
    }

    public function handle(HeroClient $client): void
    {
        if (RegistrationResponse::heroTarget() === null) {
            return;
        }
        $item = RegistrationResponse::find($this->responseId);
        if (! $item || $item->origin !== app()->environment() || ! in_array($item->hero_state, ['pending', 'waiting'], true)) {
            return;
        }

        $email = Registration::whereKey($item->registration_id)->value('email_key');
        $claim = DB::transaction(fn () => $this->claim($item, $email), attempts: 3);
        if ($claim === null) {
            return;
        }

        $result = $client->register($claim);
        DB::transaction(fn () => $this->finish($claim, $email, $result), attempts: 3);
    }

    /** Lock in the same order for claim and completion. Held predecessors remain ahead of later awards. */
    private function unresolved(RegistrationResponse $item, string $email): Builder
    {
        return RegistrationResponse::select('registration_responses.*')
            ->join('registrations', 'registrations.id', '=', 'registration_responses.registration_id')
            ->where('registrations.email_key', $email)->where('hero_event_id', $item->hero_event_id)
            ->where('origin', $item->origin)->where('hero_target', $item->hero_target)
            ->whereIn('hero_state', ['pending', 'waiting', 'held'])
            ->orderBy('registrations.accepted_at')->orderBy('registration_id')->lockForUpdate();
    }

    private function claim(RegistrationResponse $item, string $email): ?RegistrationResponse
    {
        $pair = $this->unresolved($item, $email);
        $first = $pair->first();
        $work = RegistrationResponse::lockForUpdate()->find($item->id);
        if (! $work || $work->origin !== app()->environment() || $work->hero_target !== RegistrationResponse::heroTarget()
            || $work->transport !== RegistrationResponse::mailTransport() || ! in_array($work->hero_state, ['pending', 'waiting'], true)) {
            return null;
        }

        $now = CarbonImmutable::now('UTC');
        if ($work->hero_claim_until > $now) {
            $this->release($work->hero_claim_until->ceilSecond());

            return null;
        }
        $manual = $work->hero_retry_by !== null;
        if ($manual) {
            // Never replay an interrupted officer attempt. The remote write may already have committed.
            $reason = match (true) {
                $work->hero_retry_outcome !== 'queued' => 'uncertain',
                $now->addSeconds(10) >= $work->hero_deadline->addDays(6) => 'replay_expired',
                ! RegistrationResponse::workEnabled(), ! app(HeroClient::class)->ready($work) => 'target_blocked',
                $work->hero_due_at > $now => 'rate_limited',
                ! $work->is($first) => 'predecessor',
                default => null,
            };
            if ($reason !== null) {
                $work->forceFill(['hero_state' => 'held', 'hero_claim_until' => null, 'hero_retry_outcome' => $reason])->save();

                return null;
            }
            $work->hero_retry_outcome = 'started';
        }
        if (! $manual && $now >= $work->hero_deadline) {
            $work->forceFill(['hero_state' => 'held', 'hero_error' => 'deadline', 'hero_claim_until' => null])->save();

            return null;
        }
        // Recheck inside the claim. A paused worker must not acknowledge its only wake-up.
        if (! RegistrationResponse::workEnabled() || ! app(HeroClient::class)->ready($work)) {
            $this->release(min($now->addMinutes(5), $work->hero_deadline)->ceilSecond());

            return null;
        }
        if (! $work->is($first)) {
            // A predecessor wakes us on success. The delayed check still flags a permanently blocked request.
            if ($work->hero_state !== 'waiting') {
                $work->forceFill(['hero_state' => 'waiting'])->save();
                self::enqueue($work, $work->hero_deadline);
            }

            return null;
        }
        // A backdated arrival must not race another request already sent for this pair.
        if ($pair->whereKeyNot($work->id)->where('hero_attempts', '>', 0)->first()) {
            if ($manual) {
                $work->hero_retry_outcome = 'acceptance_order_conflict';
            }
            $work->forceFill(['hero_state' => 'held', 'hero_error' => 'acceptance_order_conflict'])->save();

            return null;
        }
        if ($work->hero_due_at > $now) {
            return null;
        }

        $work->hero_state = 'pending';
        $work->hero_claim_until = $now->addSeconds(30);
        $work->hero_attempts++;
        $work->save();

        return $work;
    }

    private function finish(RegistrationResponse $claim, string $email, HeroResult $result): void
    {
        $first = $this->unresolved($claim, $email)->first();
        $work = RegistrationResponse::lockForUpdate()->find($claim->id);
        // A late response cannot overwrite a newer claim after a worker interruption.
        if (! $claim->is($work) || $work->hero_attempts !== $claim->hero_attempts || $work->hero_claim_until === null) {
            return;
        }

        $work->hero_claim_until = null;
        $work->hero_due_at = null;
        $work->hero_error = $result->error?->value;
        if ($work->hero_retry_by !== null) {
            $work->hero_retry_outcome = $claim->is($first) ? ($work->hero_error ?? 'complete') : 'acceptance_order_conflict';
        }
        if (! $claim->is($first)) {
            // Preserve the original award even when the acceptance order changed during HTTP.
            $work->hero_result = $result->data();
            $work->hero_state = 'held';
            $work->hero_error = 'acceptance_order_conflict';
            $work->save();
            if ($first?->hero_state === 'pending' && ! $first->hero_claim_until) {
                $first->forceFill(['hero_state' => 'held', 'hero_error' => 'acceptance_order_conflict'])->save();
            }

            return;
        }
        if ($result->error === null) {
            $work->hero_result = $result->data();
            $work->hero_state = 'complete';
            // Overall settlement still requires the receipt and any necessary follow-up.
            $work->save();
            SendRegistrationMessage::wake($work->id);
            $next = $this->unresolved($work, $email)->first();
            if ($next?->hero_state === 'waiting') {
                $next->forceFill(['hero_state' => 'pending'])->save();
                self::enqueue($next);
            }

            return;
        }

        $work->hero_state = 'held';
        if ($result->error->retryable()) {
            $delay = max($result->retryAfter ?? 0, min(900, 15 << min(6, $work->hero_attempts - 1)));
            $now = CarbonImmutable::now('UTC');
            // Never wrap a provider delay into an early retry. An unrepresentable date needs reconciliation.
            if ($delay > 253402300799 - $now->timestamp) {
                $work->hero_error = 'retry_after_out_of_range';
            } else {
                $work->hero_due_at = $now->addSeconds($delay);
                if ($work->hero_retry_by === null && $work->hero_due_at < $work->hero_deadline) {
                    $work->hero_state = 'pending';
                    self::enqueue($work, $work->hero_due_at);
                }
            }
        }
        $work->save();
    }
}
