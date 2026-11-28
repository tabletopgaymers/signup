<?php

namespace App\Jobs;

use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Services\MailchimpAudience;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SyncNewsletterContact implements ShouldQueue
{
    use Queueable;

    private const BACKOFF = [30, 120, 600];

    private const LEASE_SECONDS = 120;

    public int $timeout = 25;

    public int $tries = 1;

    public function __construct(public int $syncId)
    {
        $this->onConnection('database');
    }

    /** Reserve a short dispatch window. The scheduler retries even if this process dies before queue insertion. */
    public static function enqueueIfDue(int $syncId): void
    {
        if (config('services.mailchimp.enabled') !== true) {
            return;
        }

        try {
            $reserved = DB::transaction(function () use ($syncId): bool {
                $now = now('UTC');
                $sync = NewsletterSync::dispatchable($now)->lockForUpdate()->find($syncId);
                if ($sync === null) {
                    return false;
                }

                $sync->dispatch_after = now('UTC')->addSeconds(self::LEASE_SECONDS);
                $sync->save();

                return true;
            }, attempts: 3);

            if ($reserved) {
                Bus::dispatch(new self($syncId));
            }
        } catch (Throwable) {
            Log::warning('Newsletter dispatch will be recovered.', ['sync_id' => $syncId]);
        }
    }

    public function handle(MailchimpAudience $audience): void
    {
        if (config('services.mailchimp.enabled') !== true) {
            return;
        }

        $claim = $this->claim();
        if ($claim === null) {
            return;
        }
        $registration = $claim->latestRegistration;
        if ($claim->target_key !== MailchimpAudience::targetKey()) {
            $this->finish($claim->claim_token, $registration, ['outcome' => 'target_changed']);

            return;
        }
        $lookupOnly = $claim->attempts > NewsletterSync::MAX_ATTEMPTS;
        $creating = false;
        try {
            $result = $audience->lookup($registration, verifyAbsence: ! $lookupOnly);
            if (! $lookupOnly && $result['outcome'] === 'absent') {
                // An opted-in submission may arrive while lookup is running. Use the latest
                // registration at the last claim check before the create request.
                $registration = $this->currentRegistration($claim->claim_token);
                if ($registration === null) {
                    return;
                }
                $creating = true;
                $result = $audience->createPending($registration);
            }
        } catch (Throwable) {
            // Provider/client exceptions may contain the request, including credentials and contact data.
            $result = ['outcome' => 'unexpected_client_failure', 'retry' => 0, 'ambiguous_create' => $creating];
        }
        if ($lookupOnly && $result['outcome'] !== 'existing') {
            $result['outcome'] = $result['outcome'] === 'absent' ? 'reconciliation_absent' : 'reconciliation_failed';
        }

        $this->finish($claim->claim_token, $registration, $result);
    }

    private function claim(): ?NewsletterSync
    {
        return DB::transaction(function (): ?NewsletterSync {
            $now = now('UTC');
            $sync = NewsletterSync::due($now)->lockForUpdate()->find($this->syncId);
            if ($sync === null) {
                return null;
            }
            if ($sync->attempts > NewsletterSync::MAX_ATTEMPTS) {
                $sync->state = 'failed';
                $sync->outcome = 'retry_exhausted';
                $sync->http_status = null;
                $sync->next_attempt_at = $sync->dispatch_after = $sync->claim_until = $sync->claim_token = null;
                $sync->save();
                Log::warning('Newsletter sync requires follow-up.', ['sync_id' => $this->syncId, 'outcome' => 'retry_exhausted']);

                return null;
            }

            // This lease outlasts the worker and HTTP timeouts. Its token fences late results.
            $sync->attempts++;
            $sync->claim_token = (string) Str::uuid();
            $sync->claim_until = now('UTC')->addSeconds(self::LEASE_SECONDS);
            $sync->save();

            return $sync;
        }, attempts: 3);
    }

    private function currentRegistration(string $token): ?Registration
    {
        return DB::transaction(function () use ($token): ?Registration {
            $sync = $this->lockedClaim($token);

            // Leave room for the bounded create request before another worker can reclaim this address.
            return $sync !== null && $sync->claim_until > now('UTC')->addSeconds(8) ? $sync->latestRegistration : null;
        }, attempts: 3);
    }

    private function lockedClaim(string $token): ?NewsletterSync
    {
        $sync = NewsletterSync::where('claim_token', $token)->lockForUpdate()->find($this->syncId);

        return $sync !== null && $sync->claim_until > now('UTC') ? $sync : null;
    }

    private function finish(string $token, Registration $registration, array $result): void
    {
        DB::transaction(function () use ($token, $registration, $result): void {
            $sync = $this->lockedClaim($token);
            if ($sync === null) {
                return;
            }

            $outcome = $result['outcome'];
            $sync->claim_token = $sync->claim_until = $sync->dispatch_after = $sync->next_attempt_at = null;
            $sync->handled_registration_id = $registration->id;
            $sync->outcome = $outcome;
            $sync->http_status = $result['status'] ?? null;
            if (in_array($outcome, ['existing', 'confirmation_requested'], true)) {
                $sync->state = 'complete';
                if ($outcome === 'confirmation_requested') {
                    $registration->confirmation_requested = true;
                    $registration->save();
                }
            } elseif ($sync->attempts === NewsletterSync::MAX_ATTEMPTS && ($result['ambiguous_create'] ?? false)) {
                // The last POST may have landed. The next claim may only read the exact member once.
                $sync->next_attempt_at = now('UTC')->addSeconds(max(30, $result['retry'] ?? 0));
            } elseif (isset($result['retry']) && $sync->attempts < NewsletterSync::MAX_ATTEMPTS) {
                $delay = max(self::BACKOFF[$sync->attempts - 1], $result['retry']);
                $sync->next_attempt_at = now('UTC')->addSeconds($delay);
            } else {
                $sync->state = 'failed';
                Log::warning('Newsletter sync requires follow-up.', [
                    'sync_id' => $this->syncId,
                    'outcome' => $outcome,
                    'http_status' => $sync->http_status,
                    'request_id' => $result['request_id'] ?? null,
                ]);
            }
            $sync->save();
        }, attempts: 3);
    }
}
