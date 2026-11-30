<?php

namespace App\Services;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

class WinnerMail
{
    /** Disabled draws retain rehearsal behavior. Previously saved notification results remain accessible. */
    public static function enabled(): bool
    {
        return match (config('winner-mail.transport')) {
            'smtp' => self::usesSmtpCapture(),
            'graph' => true,
            default => false,
        };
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

    public function send(string $recipient, string $subject, string $html, MicrosoftGraphMail $graph): array
    {
        if (config('winner-mail.transport') === 'graph') {
            return $graph->send($recipient, $subject, $html);
        }

        $smtp = config('mail.mailers.smtp');
        $from = config('mail.from.address');
        if (config('winner-mail.transport') !== 'smtp'
            || ! self::usesSmtpCapture()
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
