<?php

namespace App\Jobs;

use App\Jobs\Middleware\ProtectRegistrationFailure;
use App\Models\NewsletterSync;
use App\Models\Registration;
use App\Services\MailchimpAudience;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

class SyncNewsletterContact implements ShouldQueue
{
    use Queueable;

    public function middleware(): array
    {
        return [new ProtectRegistrationFailure];
    }

    private const BACKOFF = [15, 30, 60, 120, 240, 480, 900];

    private const LEASE_SECONDS = 120;

    private const MAX_QUEUE_TIMESTAMP = 4294967295;

    /** IDs stay in this worker's memory. The durable claim token fences all result writes. */
    private array $participants = [];

    public int $timeout = 25;

    // Reservations and deferrals are transport attempts. Only the durable claim spends the provider budget.
    public int $tries = 48;

    // Legacy jobs are unserialized without the constructor or this field.
    public ?string $queueToken = null;

    public function __construct(public int $syncId, ?string $queueToken = null)
    {
        $this->queueToken = $queueToken;
        $this->onConnection('database');
    }

    /** Insert due work on the caller's open transaction, keeping the lease and queue row together. */
    public static function enqueueInTransaction(int $syncId, Connection $connection): void
    {
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Newsletter queue insertion requires an open transaction.');
        }

        $now = now('UTC');
        $sync = NewsletterSync::on($connection->getName())->dispatchable($now)->lockForUpdate()->find($syncId);
        if ($sync === null) {
            return;
        }

        self::enqueueOwned($sync, $connection, $now);
    }

    /** The scheduler adopts due work from before queue ownership or after terminal transport failure. */
    public static function enqueueIfDue(int $syncId): void
    {
        if (config('services.mailchimp.enabled') !== true) {
            return;
        }

        try {
            $connection = DB::connection();
            $connection->transaction(fn () => self::enqueueInTransaction($syncId, $connection), attempts: 3);
        } catch (Throwable) {
            Log::warning('Newsletter dispatch will be recovered.', ['sync_id' => $syncId]);
        }
    }

    public function handle(MailchimpAudience $audience): void
    {
        if (config('services.mailchimp.enabled') !== true) {
            $this->relinquishQueue();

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
        $lookupOnly = $claim->attempts > NewsletterSync::MAX_ATTEMPTS || $claim->write_uncertain;
        $creating = false;
        try {
            $result = $audience->lookup($registration, verifyAbsence: ! $lookupOnly);
            if ($claim->response_mode && $result['outcome'] === 'existing') {
                // A read cannot authorize a concurrent transactional-to-pending transition.
                if (($result['member_status'] ?? null) === 'transactional') {
                    $result['outcome'] = 'conditional_write_unverified';
                } elseif (! isset($result['member_status'])) {
                    $result['outcome'] = 'unknown_member_status';
                }
            }
            if ($claim->response_mode && ! $lookupOnly && $result['outcome'] === 'absent') {
                // Absence alone cannot rule out an archived contact on the new path.
                $result['outcome'] = 'archive_guard_unverified';
            }
            if (! $claim->response_mode && ! $lookupOnly && $result['outcome'] === 'absent') {
                // An opted-in submission may arrive while lookup is running. Use the latest
                // registration at the last claim check before the create request.
                $latest = $this->currentRegistration($claim->claim_token);
                if ($latest === null) {
                    DB::transaction(fn () => $this->deferPending(), attempts: 3);

                    return;
                }
                $registration = $latest;
                $creating = true;
                $result = $audience->createPending($registration);
            }
        } catch (Throwable) {
            // Provider/client exceptions may contain the request, including credentials and contact data.
            $result = ['outcome' => 'unexpected_client_failure', 'retry' => 0];
            if ($creating) {
                $result['ambiguous_create'] = true;
            }
        }
        if ($lookupOnly && $result['outcome'] !== 'existing') {
            $result['outcome'] = $result['outcome'] === 'absent' ? 'reconciliation_absent' : 'reconciliation_failed';
        }

        $this->finish($claim->claim_token, $registration, $result);
    }

    private function claim(): ?NewsletterSync
    {
        return DB::transaction(function (): ?NewsletterSync {
            $sync = NewsletterSync::localOrigin()->where('state', 'pending')->lockForUpdate()->find($this->syncId);
            if ($sync === null) {
                return null;
            }
            $readyAt = $this->readyAt($sync);
            if ($this->job instanceof DatabaseJob && $this->queueToken === null) {
                // Old payloads have their original one-try limit. Replace them atomically before processing.
                if ($sync->queue_token === null) {
                    self::enqueueOwned($sync, $sync->getConnection(), $readyAt);
                }
                $this->job->delete();

                return null;
            }
            if ($sync->queue_token !== $this->queueToken) {
                return null;
            }
            if ($readyAt > now('UTC')) {
                $this->releaseOwned($sync, $readyAt);

                return null;
            }
            if ($sync->attempts > NewsletterSync::MAX_ATTEMPTS) {
                $sync->state = 'failed';
                $sync->outcome = 'retry_exhausted';
                $sync->waitingResponses()->update(['newsletter_outcome' => 'held']);
                $sync->http_status = null;
                $sync->next_attempt_at = $sync->dispatch_after = $sync->claim_until = $sync->claim_token = null;
                $sync->queue_token = null;
                $sync->save();
                Log::warning('Newsletter sync requires follow-up.', ['sync_id' => $this->syncId, 'outcome' => 'retry_exhausted']);

                return null;
            }

            $this->participants = [];
            if ($sync->response_mode) {
                $waiting = $sync->waitingResponses()->orderBy('id')->pluck('registration_id', 'id');
                $this->participants = $waiting->keys()->all();
                if ($waiting->isNotEmpty()) {
                    // The shared pointer may now belong to a queued legacy opt-in. Read for this cohort only.
                    $sync->setRelation('latestRegistration', Registration::findOrFail($waiting->last()));
                }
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
            if ($sync === null || $sync->claim_until <= now('UTC')->addSeconds(8) || $sync->response_mode) {
                return null;
            }
            $legacy = $sync->latestRegistration;
            if ($sync->write_uncertain || ! $legacy->newsletter || $legacy->response()->exists()
                || $legacy->email_key !== $sync->email_key || $sync->target_key !== MailchimpAudience::targetKey()
                || ($legacy->newsletter_target_key !== null && $legacy->newsletter_target_key !== $sync->target_key)) {
                return null;
            }
            // A crash after sending must leave a read-only reconciliation, even with fresh consent.
            $sync->write_uncertain = true;
            $sync->save();

            return $legacy;
        }, attempts: 3);
    }

    private function lockedClaim(string $token): ?NewsletterSync
    {
        $sync = NewsletterSync::localOrigin()->where('claim_token', $token)->lockForUpdate()->find($this->syncId);

        return $sync !== null && $sync->claim_until > now('UTC') ? $sync : null;
    }

    private function finish(string $token, Registration $registration, array $result): void
    {
        DB::transaction(function () use ($token, $registration, $result): void {
            $sync = $this->lockedClaim($token);
            if ($sync === null) {
                $this->deferPending();

                return;
            }

            $outcome = $result['outcome'];
            $now = now('UTC')->toImmutable();
            $delay = match (true) {
                // The last POST may have landed. The next claim may only read the exact member once.
                $sync->attempts === NewsletterSync::MAX_ATTEMPTS && ($result['ambiguous_create'] ?? false) => max(30, $result['retry'] ?? 0),
                isset($result['retry']) && $sync->attempts < NewsletterSync::MAX_ATTEMPTS => max(self::BACKOFF[$sync->attempts - 1], $result['retry']),
                default => null,
            };
            // jobs.available_at is an unsigned 32-bit timestamp. Hold impossible delays before doing date arithmetic.
            if ($delay !== null && $delay > self::MAX_QUEUE_TIMESTAMP - $now->ceilSecond()->timestamp) {
                $outcome = NewsletterSync::RETRY_AFTER_OUT_OF_RANGE;
                $delay = null;
            }
            if (isset($result['ambiguous_create'])) {
                $sync->write_uncertain = $result['ambiguous_create'];
            } elseif (in_array($outcome, ['existing', 'confirmation_requested'], true)) {
                $sync->write_uncertain = false;
            }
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
            } elseif ($delay !== null) {
                $sync->next_attempt_at = $now->addSeconds($delay);
            } else {
                $sync->state = 'failed';
                Log::warning('Newsletter sync requires follow-up.', [
                    'sync_id' => $this->syncId,
                    'outcome' => $outcome,
                    'http_status' => $sync->http_status,
                    'request_id' => $result['request_id'] ?? null,
                ]);
            }
            $this->saveResponses($sync, $result);
            if ($sync->state !== 'pending') {
                $sync->queue_token = null;
            }
            $sync->save();
            if ($sync->next_attempt_at !== null) {
                $this->releaseOwned($sync, $sync->next_attempt_at);
            }
        }, attempts: 3);
    }

    /** Settle only the consent set observed before the lookup. Later opt-ins require their own read. */
    private function saveResponses(NewsletterSync $sync, array $result): void
    {
        $status = $result['member_status'] ?? null;
        $outcome = match ($sync->state) {
            'pending' => 'retrying',
            'complete' => $status ?? 'held',
            default => 'held',
        };
        if ($this->participants !== []) {
            $sync->waitingResponses()->whereKey($this->participants)->update([
                'newsletter_status' => $status, 'newsletter_outcome' => $outcome,
            ]);
            foreach ($this->participants as $id) {
                SendRegistrationMessage::wake($id);
            }
        }
        if ($sync->state === 'pending') {
            return;
        }

        $later = $sync->waitingResponses();
        if (! $sync->canRefresh()) {
            $later->update(['newsletter_outcome' => 'held']);

            return;
        }
        // Alternate modes only after safe settlement. Each gets a fresh lookup and its own result.
        if ($sync->response_mode && ! $sync->latestRegistration->response()->exists()) {
            $sync->response_mode = false;
        } elseif ($id = $later->orderByDesc('id')->value('registration_id')) {
            $sync->response_mode = true;
            $sync->latest_registration_id = $id;
        } else {
            return;
        }
        $sync->state = 'pending';
        $sync->attempts = 0;
        $sync->next_attempt_at = now('UTC');
    }

    private static function enqueueOwned(NewsletterSync $sync, Connection $connection, CarbonInterface $readyAt): void
    {
        self::requireDatabaseQueue($connection);
        $sync->queue_token = (string) Str::uuid();
        $sync->dispatch_after = null;
        $sync->save();

        // The queue row and ownership become visible together, including initial registration writes.
        $job = (new self($sync->id, $sync->queue_token))->beforeCommit();
        if ($readyAt > now('UTC')) {
            $job->delay($readyAt->avoidMutation()->ceilSecond());
        }
        Bus::dispatch($job);
    }

    private function readyAt(NewsletterSync $sync): CarbonInterface
    {
        return max($sync->next_attempt_at, $sync->claim_until, now('UTC')->toImmutable());
    }

    private function deferPending(): void
    {
        $sync = NewsletterSync::where('state', 'pending')->where('queue_token', $this->queueToken)
            ->lockForUpdate()->find($this->syncId);
        if ($sync !== null) {
            $this->releaseOwned($sync, $this->readyAt($sync));
        }
    }

    private function releaseOwned(NewsletterSync $sync, CarbonInterface $readyAt): void
    {
        if ($this->job instanceof DatabaseJob) {
            self::requireDatabaseQueue($sync->getConnection());
            // DatabaseJob replaces the reservation inside this same transaction.
            $this->release($readyAt->avoidMutation()->ceilSecond());
        }
    }

    private static function requireDatabaseQueue(Connection $connection): void
    {
        $queue = Queue::connection('database');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== $connection) {
            throw new LogicException('Newsletter work and its queue must use the same database connection.');
        }
    }

    /** Let the scheduler replace a job whose transport budget was exhausted, preserving durable attempts. */
    public function failed(): void
    {
        $this->relinquishQueue();
    }

    private function relinquishQueue(): void
    {
        if ($this->queueToken !== null) {
            NewsletterSync::localOrigin()->where('queue_token', $this->queueToken)->whereKey($this->syncId)
                ->update(['queue_token' => null, 'dispatch_after' => null]);
        }
    }
}
