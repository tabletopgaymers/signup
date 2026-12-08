<?php

namespace App\Services;

use App\Models\GiveawayWinner;
use App\Support\StageRehearsal;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Message;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

class WinnerMail
{
    /** Disabled draws retain rehearsal behavior. Previously saved notification results remain accessible. */
    public static function enabled(): bool
    {
        if (app()->environment('stage')) {
            return self::stageCaptureReady();
        }

        return match (config('winner-mail.transport')) {
            'smtp' => self::usesSmtpCapture(),
            'graph' => true,
            default => false,
        };
    }

    /** Stage has one explicit, authenticated capture path and one database queue per run. */
    private static function stageCaptureReady(): bool
    {
        $run = StageRehearsal::run();
        $smtp = config('mail.mailers.smtp');
        if (! StageRehearsal::captureRequested() || $run === null || StageRehearsal::captureEventIds() === []
            || StageRehearsal::captureEmails() === null || config('winner-mail.transport') !== 'smtp' || config('winner-mail.queue') !== 'signup-stage-'.$run
            || config('services.mailchimp.enabled') === true
            || config('queue.connections.database.driver') !== 'database' || config('queue.connections.database.table') !== 'jobs'
            || $smtp['transport'] !== 'smtp' || ! blank($smtp['url'])
            || $smtp['host'] !== 'smtp-testmail.tabletopgaymers.org' || $smtp['scheme'] !== 'smtps'
            || (string) $smtp['port'] !== '1025' || ! filled($smtp['username']) || ! filled($smtp['password'])
            || array_diff(array_keys($smtp), ['transport', 'scheme', 'url', 'host', 'port', 'username', 'password', 'local_domain', 'timeout']) !== []) {
            return false;
        }
        try {
            $queue = Queue::connection('database');

            return $queue::class === DatabaseQueue::class && $queue->getDatabase() === DB::connection()
                && app(StageRehearsal::class)->connectedStageWriter($queue->getDatabase());
        } catch (InvalidArgumentException|QueryException) {
            return false;
        }
    }

    /** Herd is local; the named Mailpit server also captures messages from remote Dev. */
    private static function usesSmtpCapture(): bool
    {
        $smtp = config('mail.mailers.smtp');
        $localCapture = app()->environment('local')
            && in_array($smtp['host'], ['127.0.0.1', 'localhost', '::1'], true);
        $mailpitCapture = app()->environment('local', 'development')
            && $smtp['host'] === 'smtp-testmail.tabletopgaymers.org'
            && $smtp['scheme'] === 'smtps'
            && (string) $smtp['port'] === '1025'
            && filled($smtp['username'])
            && filled($smtp['password']);

        return blank($smtp['url']) && ($localCapture || $mailpitCapture);
    }

    public function send(string $recipient, string $subject, string $html, MicrosoftGraphMail $graph, ?GiveawayWinner $winner = null): array
    {
        $stage = app()->environment('stage');
        if ($stage) {
            // Check the saved address and event again immediately before using the only allowed Stage transport.
            if (! self::stageCaptureReady() || $winner === null || $recipient !== $winner->email || ! StageRehearsal::allowsWinner($winner)) {
                return ['outcome' => 'failed'];
            }
        } elseif (config('winner-mail.transport') === 'graph') {
            return $graph->send($recipient, $subject, $html);
        }

        $smtp = config('mail.mailers.smtp');
        $from = config('mail.from.address');
        if (config('winner-mail.transport') !== 'smtp'
            || (! $stage && ! self::usesSmtpCapture())
            || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ['outcome' => 'failed'];
        }

        try {
            $sent = Mail::build(array_replace($smtp, ['timeout' => 10]))
                ->html($html, fn (Message $message) => $message->from($from, config('mail.from.name'))
                    ->replyTo($from)->to($recipient)->subject($subject));

            return ['outcome' => $sent === null ? 'failed' : 'accepted'];
        } catch (UnexpectedResponseException $exception) {
            $status = $exception->getCode();

            return match (intdiv($status, 100)) {
                4 => ['outcome' => 'temporary', 'status' => $status],
                5 => ['outcome' => 'failed', 'status' => $status],
                default => ['outcome' => 'uncertain'],
            };
        } catch (TransportExceptionInterface) {
            return ['outcome' => 'uncertain'];
        }
    }
}
