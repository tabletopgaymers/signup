<?php

namespace App\Support;

use App\Jobs\SendWinnerNotification;
use App\Models\GiveawayDraw;
use App\Models\WinnerNotification;
use App\Services\WinnerMail;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class ReadinessTarget
{
    public const SCHEMAS = [
        'scenarios' => 'signup_readiness_scenarios',
        'volume' => 'signup_readiness_volume',
    ];

    /** Verify both Laravel's config and the active connection on the dedicated rehearsal server. */
    public static function verify(string $profile, ?string $schema): void
    {
        if (! app()->environment('local') || $schema === null || (self::SCHEMAS[$profile] ?? null) !== $schema) {
            throw new RuntimeException('Select the exact disposable schema for a local rehearsal.');
        }

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mariadb' || $connection->getConfig('host') !== '127.0.0.1'
            || (int) $connection->getConfig('port') !== 13367 || $connection->getDatabaseName() !== $schema
            || $connection->getConfig('unix_socket') || $connection->getConfig('write')) {
            throw new RuntimeException('Laravel is configured for a different server or schema.');
        }

        $identity = $connection->selectOne('select database() as active_schema, @@port as active_port', [], false);
        if ($identity->active_schema !== $schema || (int) $identity->active_port !== 13367
            || config('services.mailchimp.enabled') === true || config('winner-mail.transport') === 'graph') {
            throw new RuntimeException('Connected target or provider settings fail the rehearsal guard.');
        }
    }

    public const WINNER_QUEUE = 'readiness-winners';

    public const RECOVERY_RECIPIENT = 'recovery-winner@example.test';

    /** Check the standard database connector's table and the resolved queue writer against the inspected jobs table. */
    public static function verifyWinnerQueue(): void
    {
        $settings = config('queue.connections.database');
        if (($settings['driver'] ?? null) !== 'database' || ($settings['table'] ?? null) !== 'jobs'
            || ($settings['queue'] ?? null) !== 'readiness-newsletter' || config('winner-mail.queue') !== self::WINNER_QUEUE) {
            throw new RuntimeException('Use the isolated database queues on the jobs table.');
        }
        $queue = Queue::connection('database');
        if ($queue::class !== DatabaseQueue::class || $queue->getDatabase() !== DB::connection()
            || $queue->getQueue(null) !== 'readiness-newsletter') {
            throw new RuntimeException('Laravel resolved a different database queue or writer.');
        }
    }

    public static function verifyCapture(): void
    {
        if (config('winner-mail.transport') !== 'smtp' || ! WinnerMail::enabled()
            || config('mail.mailers.smtp.host') !== 'smtp-testmail.tabletopgaymers.org') {
            throw new RuntimeException('Use the approved capture-only SMTP transport for this check.');
        }
    }

    public static function validRunTag(string $tag): bool
    {
        return preg_match('/\A[a-z0-9][a-z0-9-]{5,39}\z/', $tag) === 1;
    }

    /** Include future deadlines and retries, so the next scheduler ticks cannot pick up another draw or notification. */
    public static function verifyNoOtherWinnerWork(?int $notificationId = null): void
    {
        $unreleased = GiveawayDraw::whereNotNull('dispatch_deadline_at')->whereNull('results_released_at')->exists();
        $unfinished = WinnerNotification::whereIn('send_state', ['pending', 'sending'])
            ->when($notificationId !== null, fn ($query) => $query->whereKeyNot($notificationId))->exists();
        if ($unreleased || $unfinished) {
            throw new RuntimeException('Resolve existing winner work before rehearsing scheduler recovery.');
        }
    }

    /** Read without reserving the job. Match Laravel's exact serialized command without deserializing stored data. */
    public static function verifiedRecoveryJob(int $notificationId, string $tag): int
    {
        self::verifyWinnerQueue();
        self::verifyNoOtherWinnerWork($notificationId);
        $job = DB::table('jobs')->limit(2)->get();
        $notice = WinnerNotification::with('winner.draw')->find($notificationId);
        $draw = $notice?->winner?->draw;
        if (! self::validRunTag($tag) || $job->count() !== 1 || DB::table('failed_jobs')->exists()
            || $draw === null || ! $draw->resultsAvailable() || $notice->kind !== 'initial'
            || $notice->subject !== null || $draw->message_subject !== 'Signup readiness '.$tag
            || $notice->winner->email !== self::RECOVERY_RECIPIENT
            || $notice->send_state !== 'pending' || $notice->queued_attempt !== 1 || $notice->attempts !== 0
            || $notice->queue_outcome !== null || $notice->claim_expires_at !== null) {
            throw new RuntimeException('The isolated queue or saved recovery fixture does not match.');
        }

        $record = $job->sole();
        $payload = json_decode($record->payload, true);
        if ($record->queue !== self::WINNER_QUEUE || $record->reserved_at !== null || (int) $record->attempts !== 0
            || (int) $record->available_at > now()->timestamp
            || ($payload['job'] ?? null) !== 'Illuminate\\Queue\\CallQueuedHandler@call'
            || ($payload['data']['commandName'] ?? null) !== SendWinnerNotification::class
            || ($payload['data']['command'] ?? null) !== serialize(new SendWinnerNotification($notificationId, 1))) {
            throw new RuntimeException('The sole job does not match the first send attempt for the reviewed notification.');
        }

        return (int) $record->id;
    }
}
