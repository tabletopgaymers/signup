<?php

namespace App\Models;

use App\Services\MailchimpAudience;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NewsletterSync extends Model
{
    public const MAX_ATTEMPTS = 8;

    public const RETRY_AFTER_OUT_OF_RANGE = 'retry_after_out_of_range';

    // This key cannot be a target hash. Missing configuration retains consent for follow-up only.
    private const UNCONFIGURED_TARGET = 'unconfigured';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'response_mode' => 'boolean',
            'write_uncertain' => 'boolean',
            'attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'dispatch_after' => 'immutable_datetime',
            'claim_until' => 'immutable_datetime',
        ];
    }

    public function latestRegistration(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'latest_registration_id');
    }

    /** Null origin belongs to pre-rollout legacy rows. Never run copied work on Stage. */
    #[Scope]
    protected function localOrigin(Builder $query): void
    {
        if (app()->environment('stage')) {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where(fn (Builder $origin) => $origin->where('origin', app()->environment())
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('origin')->where('response_mode', false)));
    }

    /** The worker snapshots these IDs under the sync lock, never matching by the latest registration alone. */
    public function waitingResponses(): Builder
    {
        return RegistrationResponse::where('origin', app()->environment())
            ->whereIn('newsletter_outcome', ['waiting', 'retrying'])
            ->whereIn('registration_id', Registration::select('id')->where('newsletter', true)
                ->where('email_key', $this->email_key)->where('newsletter_target_key', $this->target_key));
    }

    /** Called in the registration transaction. The no-op upsert creates or locks work for this target and address. */
    public static function record(Registration $registration): self
    {
        $target = MailchimpAudience::targetKey() ?? self::UNCONFIGURED_TARGET;
        $configured = $target !== self::UNCONFIGURED_TARGET;
        if ($configured) {
            // Record the exact audience of this consent in the same transaction as its work and job.
            $registration->forceFill(['newsletter_target_key' => $target])->save();
        }
        $response = $registration->response;
        self::upsert([[
            'response_mode' => $response !== null,
            'email_key' => $registration->email_key,
            'target_key' => $target,
            'origin' => app()->environment(),
            'latest_registration_id' => $registration->id,
            'state' => $configured ? 'pending' : 'failed',
            'outcome' => $configured ? null : 'configuration',
            'next_attempt_at' => $configured ? $registration->accepted_at->format('Y-m-d H:i:s.u') : null,
        ]], ['target_key', 'email_key'], ['email_key']);
        $sync = self::query()->where('target_key', $target)->where('email_key', $registration->email_key)
            ->lockForUpdate()->sole();
        if ($sync->origin !== null && $sync->origin !== app()->environment()) {
            return $sync;
        }
        if ($sync->latest_registration_id !== $registration->id) {
            $previous = $sync->latestRegistration()->lockForUpdate()->firstOrFail();
            $newer = [$registration->accepted_at, $registration->id] > [$previous->accepted_at, $previous->id];
            if (($newer || $response) && $sync->canRefresh()) {
                $sync->latest_registration_id = $registration->id;
                $sync->response_mode = $response !== null;
                $sync->state = 'pending';
                $sync->attempts = 0;
                $sync->next_attempt_at = $registration->accepted_at;
                $sync->handled_registration_id = $sync->outcome = $sync->http_status = null;
            } elseif (! $sync->canRefresh()) {
                // Waiting responses have their own IDs. Reserve the shared pointer for any outstanding
                // legacy consent without changing the mode of an already queued or in-flight lookup.
                $previousLegacy = ! $previous->response()->exists();
                $incomingLegacy = $response === null;
                if ($previousLegacy === $incomingLegacy ? $newer : $incomingLegacy) {
                    $sync->latest_registration_id = $registration->id;
                }
            }
        }
        if ($response && $configured && $registration->newsletter && $response->origin === app()->environment()) {
            $sync->origin = app()->environment();
            if ($sync->state === 'pending') {
                $response->forceFill(['newsletter_outcome' => 'waiting'])->save();
            }
        }
        $sync->save();

        return $sync;
    }

    /** New consent never releases a previous ambiguous write or overrides an exhausted provider budget. */
    public function canRefresh(): bool
    {
        return ! $this->write_uncertain && ($this->state === 'complete'
            || ($this->state === 'failed' && in_array($this->outcome, [
                'conditional_write_unverified', 'archive_guard_unverified',
            ], true)));
    }

    /** Expired claims are eligible for reconciliation by the same lookup-first worker. */
    #[Scope]
    protected function due(Builder $query, CarbonInterface $now): void
    {
        $instant = $now->format('Y-m-d H:i:s.u');
        $query->localOrigin()->where('state', 'pending')->where('next_attempt_at', '<=', $instant)
            ->where(fn (Builder $claim) => $claim->whereNull('claim_until')->orWhere('claim_until', '<=', $instant));
    }

    #[Scope]
    protected function dispatchable(Builder $query, CarbonInterface $now): void
    {
        // Queue-owned work already has a durable reservation or delayed job, even if the worker is paused.
        $query->due($now)->whereNull('queue_token')->where(fn (Builder $dispatch) => $dispatch->whereNull('dispatch_after')
            ->orWhere('dispatch_after', '<=', $now->format('Y-m-d H:i:s.u')));
    }
}
