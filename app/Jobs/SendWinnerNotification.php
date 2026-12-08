<?php

namespace App\Jobs;

use App\Actions\DispatchWinnerNotifications;
use App\Models\WinnerNotification;
use App\Models\WinnerNotificationAttempt;
use App\Services\MicrosoftGraphMail;
use App\Services\WinnerMail;
use App\Services\WinnerMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendWinnerNotification implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    // The database claim is longer than both HTTP calls, even when the worker cannot enforce its timeout.
    public int $timeout = 45;

    public int $tries = 0;

    public function __construct(public int $notificationId, public int $attemptNumber) {}

    public function handle(WinnerMail $mail, MicrosoftGraphMail $graph, WinnerMessage $messages, DispatchWinnerNotifications $dispatch): void
    {
        if (app()->environment('stage') && (! WinnerMail::enabled()
            || $this->job?->getConnectionName() !== 'database' || $this->job?->getQueue() !== config('winner-mail.queue'))) {
            // A misconfigured worker must leave the saved attempt untouched for the scoped worker.
            $this->release(60);

            return;
        }

        $claim = DB::transaction(function (): ?WinnerNotificationAttempt {
            $notification = WinnerNotification::lockForUpdate()->find($this->notificationId);
            if ($notification === null || $notification->send_state !== 'pending'
                || $notification->queued_attempt !== $this->attemptNumber
                || $notification->attempts + 1 !== $this->attemptNumber || $this->attemptNumber > 3) {
                return null;
            }

            $now = now('UTC');
            if ($notification->next_attempt_at?->gt($now)) {
                $this->release($notification->next_attempt_at);

                return null;
            }

            $expires = $now->copy()->addMinutes(2);
            $notification->update([
                'send_state' => 'sending',
                'attempts' => $this->attemptNumber,
                'queued_attempt' => null,
                'claim_expires_at' => $expires,
            ]);

            return $notification->sendAttempts()->create([
                'attempt_number' => $this->attemptNumber,
                'claimed_at' => $now,
                'expires_at' => $expires,
            ]);
        }, attempts: 3);

        if ($claim === null) {
            return;
        }

        $notification = WinnerNotification::with('winner.draw')->findOrFail($this->notificationId);
        $winner = $notification->winner;
        $draw = $winner->draw;

        try {
            $message = $messages->personalize(
                $notification->subject ?? $draw->message_subject, $notification->html ?? $draw->message_html,
                $winner->first_name, $winner->last_name, $draw->event_name,
            );
            $result = $mail->send($winner->email, $message['subject'], $message['html'], $graph, $winner);
        } catch (Throwable) {
            // An unexpected failure after claiming can leave acceptance unknown. Never replay this send.
            $result = ['outcome' => 'uncertain'];
        }

        $retry = DB::transaction(function () use ($result, $claim): bool {
            $notification = WinnerNotification::lockForUpdate()->findOrFail($this->notificationId);
            $claim->refresh();
            if ($claim->finished_at !== null || $notification->send_state !== 'sending'
                || $notification->attempts !== $claim->attempt_number) {
                return false;
            }

            $now = now('UTC');
            $outcome = $result['outcome'];
            $delay = $result['delay'] ?? ($this->attemptNumber === 1 ? 30 : 120);
            // jobs.available_at is an unsigned 32-bit Unix timestamp. Never substitute an earlier delay.
            $retry = $outcome === 'temporary' && $this->attemptNumber < 3 && $delay <= 4294967295 - $now->timestamp;
            $claim->update([
                'finished_at' => $now,
                'outcome' => $outcome,
                'provider_status' => $result['status'] ?? null,
                'correlation_id' => $result['correlation'] ?? null,
            ]);
            $notification->update([
                'send_state' => $retry ? 'pending' : ($outcome === 'temporary' ? 'failed' : $outcome),
                'next_attempt_at' => $retry ? $now->addSeconds($delay) : null,
                'claim_expires_at' => null,
            ]);

            return $retry;
        }, attempts: 3);

        if ($retry) {
            $dispatch->enqueue($this->notificationId);
        }
    }

    /** A reservation failure before a claim leaves pending work for the scheduler. Never reset a started send. */
    public function failed(): void
    {
        WinnerNotification::whereKey($this->notificationId)->where('send_state', 'pending')
            ->where('queued_attempt', $this->attemptNumber)->update(['queued_attempt' => null]);
    }

    public static function expireClaim(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $now = now('UTC');
            $notification = WinnerNotification::where('send_state', 'sending')->where('claim_expires_at', '<=', $now)
                ->lockForUpdate()->find($id);
            if ($notification === null) {
                return;
            }

            $notification->sendAttempts()->where('attempt_number', $notification->attempts)->whereNull('finished_at')
                ->update(['finished_at' => $now, 'outcome' => 'uncertain']);
            $notification->update(['send_state' => 'uncertain', 'claim_expires_at' => null]);
        }, attempts: 3);
    }
}
