<?php

namespace App\Actions;

use App\Jobs\SendWinnerNotification;
use App\Models\Event;
use App\Models\GiveawayDraw;
use App\Models\WinnerNotification;
use App\Services\WinnerMail;
use App\Support\StageRehearsal;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

class DispatchWinnerNotifications
{
    public function initial(GiveawayDraw $draw): void
    {
        if (app()->environment('stage')) {
            $event = Event::query()->useWritePdo()->find($draw->event_id);
            if ($event === null || ! WinnerMail::enabled() || ! StageRehearsal::allowsEvent($event)) {
                return;
            }
        }

        if ($draw->dispatch_deadline_at === null || $draw->results_released_at !== null) {
            return;
        }

        foreach ($draw->notifications()->lazyById(100, 'winner_notifications.id', 'id') as $notification) {
            if (now('UTC')->gte($draw->dispatch_deadline_at)) {
                break;
            }

            $this->enqueue($notification->id, initial: true, deadline: $draw->dispatch_deadline_at);
        }

        $this->releaseResults($draw->id);
    }

    /** Publish the saved list with one draw update. Pending queue outcomes must not make this wait for notification row locks. */
    public function releaseResults(int $drawId): void
    {
        GiveawayDraw::whereKey($drawId)->whereNotNull('dispatch_deadline_at')->whereNull('results_released_at')
            ->update(['results_released_at' => now('UTC')]);
    }

    public function enqueue(int $notificationId, bool $initial = false, ?CarbonInterface $deadline = null): void
    {
        $this->withShortLockWait(function () use ($notificationId, $initial, $deadline): void {
            $locked = false;
            try {
                DB::transaction(function () use ($notificationId, $initial, $deadline, &$locked): void {
                    $notification = WinnerNotification::lockForUpdate()->find($notificationId);
                    if ($notification === null || $notification->send_state !== 'pending' || $notification->queued_attempt !== null
                        || ($initial && $notification->queue_outcome !== null) || $deadline?->lte(now('UTC'))) {
                        return;
                    }

                    if (app()->environment('stage')
                        && (! WinnerMail::enabled() || ! StageRehearsal::allowsWinner($notification->winner))) {
                        return;
                    }

                    $locked = true;
                    $job = new SendWinnerNotification($notification->id, $notification->attempts + 1);
                    $queue = Queue::connection('database');
                    // The job insertion and its durable acknowledgement must commit on the same connection.
                    if ($queue->getDatabase() !== $notification->getConnection()) {
                        throw new \RuntimeException('Winner notifications require the application database queue connection.');
                    }

                    $queue->later($notification->next_attempt_at ?? now('UTC'), $job, '', config('winner-mail.queue'));
                    $notification->queued_attempt = $job->attemptNumber;
                    if ($initial || $notification->kind === 'follow-up' && $notification->queue_outcome === null) {
                        $notification->queue_outcome = 'queued';
                    }
                    $notification->save();
                });
            } catch (Throwable) {
                if (! $initial || ! $locked) {
                    return;
                }

                try {
                    WinnerNotification::whereKey($notificationId)->whereNull('queue_outcome')
                        ->whereNull('queued_attempt')->where('attempts', 0)->update(['queue_outcome' => 'failed']);
                } catch (QueryException) {
                    // An interrupted or contended write leaves the first outcome unconfirmed after release.
                }
            }
        });
    }

    /** Apply short lock waits just for this enqueue on the same writer session used by the database queue. */
    private function withShortLockWait(Closure $enqueue): void
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mariadb', 'mysql'], true)) {
            $enqueue();

            return;
        }

        $settings = $connection->selectOne('select @@session.innodb_lock_wait_timeout as row_wait, @@session.lock_wait_timeout as metadata_wait', [], false);
        $connection->statement('set session innodb_lock_wait_timeout = 1, lock_wait_timeout = 1');
        try {
            $enqueue();
        } finally {
            $connection->statement('set session innodb_lock_wait_timeout = ?, lock_wait_timeout = ?', [$settings->row_wait, $settings->metadata_wait]);
        }
    }
}
