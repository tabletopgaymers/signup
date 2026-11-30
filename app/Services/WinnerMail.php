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
            'smtp' => app()->environment('local'),
            'graph' => true,
            default => false,
        };
    }

    public function send(string $recipient, string $subject, string $html, MicrosoftGraphMail $graph): array
    {
        if (config('winner-mail.transport') === 'graph') {
            return $graph->send($recipient, $subject, $html);
        }

        $smtp = config('mail.mailers.smtp');
        $from = config('mail.from.address');
        $localCapture = in_array($smtp['host'], ['127.0.0.1', 'localhost', '::1'], true);
        // The hosted test inbox is the only remote endpoint allowed for local winner mail.
        $mailpitCapture = $smtp['host'] === 'smtp-testmail.tabletopgaymers.org'
            && $smtp['scheme'] === 'smtps'
            && (string) $smtp['port'] === '1025';
        if (! self::enabled()
            || config('winner-mail.transport') !== 'smtp'
            || (! $localCapture && ! $mailpitCapture)
            || filled($smtp['url'])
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
