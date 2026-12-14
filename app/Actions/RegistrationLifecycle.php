<?php

namespace App\Actions;

use App\Jobs\ResolveHeroRegistration;
use App\Jobs\SendRegistrationMessage;
use App\Models\Registration;
use App\Models\RegistrationMessage;
use App\Models\RegistrationResponse;
use App\Services\HeroClient;
use App\Services\RegistrationMail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class RegistrationLifecycle
{
    /** Called under the response lock on acceptance, reconciliation and the scheduled sweep. */
    public static function settle(RegistrationResponse $work): void
    {
        if (! self::owns($work)) {
            return;
        }
        $messages = RegistrationMessage::where('response_id', $work->id)->lockForUpdate()->get()->keyBy('kind');
        $receipt = $messages->get('receipt');
        $follow = $messages->get('follow_up');
        $hero = $work->hero_result;
        $now = CarbonImmutable::now('UTC');
        $personal = in_array($hero['hero_status'] ?? null, ['invitation_ready', 'registration_required'], true);
        $expired = $personal && ($hero['next_step_expires_at'] ?? '') <= $now->toISOString();
        $needsFollow = $personal && $receipt?->state === 'accepted' && $receipt->fallback
            && ! $receipt->link_held && ! $expired;
        $finished = $receipt && in_array($receipt->state, ['accepted', 'cancelled'], true)
            && (! $needsFollow || $follow) && $messages->every(fn ($message) =>
                in_array($message->state, ['accepted', 'cancelled'], true) && $message->claim_until === null);

        // Expired and definitively withheld credentials must disappear even while other work is held.
        if (isset($hero['next_step_url']) && ($expired || $finished || $messages->contains('link_held', true)
            || $messages->contains('state', 'held') || $work->hero_state === 'held')) {
            unset($hero['next_step_url']);
            $work->hero_result = $hero;
        }

        $heroDone = $work->hero_state === 'complete' && $work->hero_claim_until === null;
        $heroClosed = $heroDone || ($work->hero_state === 'held'
            && ($work->hero_retry_by !== null || $work->hero_deadline->addDays(6) <= $now));
        if ($heroClosed && ($finished || $messages->contains('state', 'held')) && $work->hero_payload !== []) {
            // The non-null encrypted column remains compatible with previously captured rows.
            $work->hero_payload = [];
        }
        if ($finished && $heroDone && ! in_array($work->newsletter_outcome, ['waiting', 'retrying'], true)) {
            $work->settled_at = $now;
        }
        if ($work->isDirty()) {
            $work->save();
        }
    }

    private static function owns(RegistrationResponse $work): bool
    {
        return $work->settled_at === null && app(HeroClient::class)->matchesTarget($work);
    }

    /** Older forms accepted some RFC addresses the transport rejects. Never invent a send attempt. */
    public static function holdInvalidRecipient(RegistrationResponse $work, RegistrationMessage $receipt, string $email): void
    {
        if (self::owns($work) && RegistrationMail::enabled() && ! RegistrationMail::acceptsAddress($email)
            && $receipt->state === 'waiting' && $receipt->claim_until === null && ! $receipt->attempts()->exists()) {
            $receipt->update(['state' => 'held']);
            self::settle($work);
        }
    }

    /** Sweep durable work only. A lost transport acknowledgement is never evidence that sending failed. */
    public function recover(int $id): void
    {
        DB::transaction(function () use ($id) {
            $work = RegistrationResponse::lockForUpdate()->find($id);
            if (! $work || ! self::owns($work)) {
                return;
            }

            $now = CarbonImmutable::now('UTC');
            $messages = RegistrationMessage::where('response_id', $id)->lockForUpdate()->get()->keyBy('kind');
            foreach ($messages as $message) {
                if ($message->state === 'sending' && $message->claim_until <= $now) {
                    $message->attempts()->where('outcome', 'sending')->update(['outcome' => 'uncertain']);
                    $message->update(['state' => 'uncertain', 'claim_until' => null]);
                }
            }
            self::settle($work);
            if ($work->settled_at !== null) {
                return;
            }

            if (RegistrationResponse::workEnabled() && $work->hero_claim_until <= $now
                && in_array($work->hero_state, ['pending', 'waiting'], true)) {
                $due = $work->hero_state === 'waiting' ? $work->hero_deadline : max($now, $work->hero_due_at);
                // A paused worker releases for up to five minutes. A later deadline job
                // cannot cover an immediate successor wake or an earlier provider retry.
                if (! app(HeroClient::class)->ready($work) && $work->hero_retry_by === null) {
                    $due = max($due, min($now->addMinutes(5), $work->hero_deadline));
                }
                if (! $this->queued(ResolveHeroRegistration::class, $id, $due)) {
                    ResolveHeroRegistration::enqueue($work, $due);
                }
            }

            $receipt = $messages->get('receipt');
            if (! $receipt || ! RegistrationMail::enabled()) {
                return;
            }
            $registration = Registration::findOrFail($work->registration_id);
            self::holdInvalidRecipient($work, $receipt, $registration->email);
            if (! RegistrationMail::permits($work, $registration->email)
                || ($work->hero_payload['email_address'] ?? null) !== $registration->email) {
                return;
            }
            $message = $messages->get('follow_up', $receipt);
            $deadline = $registration->accepted_at->addMinutes(5);
            if ($message->state === 'accepted' && $message->fallback && ! $message->link_held
                && $work->hero_state === 'complete' && isset($work->hero_result['next_step_url'])) {
                $due = max($now, $message->check_after);
            } elseif (in_array($message->state, ['waiting', 'checking'], true) && $message->claim_until <= $now) {
                $due = max($now, $message->check_after);
                if ($message->kind === 'receipt') {
                    $ready = $work->hero_state === 'complete' && $work->newsletter_outcome !== 'waiting' && ! $message->link_held;
                    $due = $ready ? min($due, $deadline) : $deadline;
                }
                $due = max($now, $due, $message->due_at);
            } else {
                return;
            }
            if (! $this->queued(SendRegistrationMessage::class, $id, $due)) {
                SendRegistrationMessage::wake($id, $due);
            }
        }, attempts: 3);
    }

    /** Include reservations and delayed jobs without unserializing queue contents. */
    private function queued(string $class, int $id, CarbonImmutable $due): bool
    {
        $jobs = DB::table(config('queue.connections.database.table'))->where('queue', 'registration-responses')
            ->where('payload->data->commandName', $class)
            ->where('available_at', '<=', $due->ceilSecond()->timestamp);
        foreach ($jobs->cursor() as $job) {
            $command = json_decode($job->payload, true)['data']['command'] ?? '';
            if (str_contains($command, serialize('responseId').serialize($id))) {
                return true;
            }
        }

        return false;
    }
}
