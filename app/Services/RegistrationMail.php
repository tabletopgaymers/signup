<?php

namespace App\Services;

use App\Models\RegistrationResponse;
use App\Support\RegistrationConfirmation;
use LogicException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

class RegistrationMail
{
    private const HOST = 'smtp-testmail.tabletopgaymers.org';

    /** Only a newly enrolled local rehearsal can send. A missing Hero API key must not prevent fallback. */
    public static function enabled(): bool
    {
        return app()->environment('local', 'testing') && config('services.registration_mail.enabled') === true
            && config('services.registration_mail.transport') === 'smtp'
            && config('services.hero.work_enabled') === true && config('services.hero.capture_enabled') === false;
    }

    public static function permits(RegistrationResponse $work, string $recipient): bool
    {
        $smtp = config('mail.mailers.smtp');

        return self::enabled() && $work->origin === app()->environment() && $work->transport === 'smtp'
            && $work->hero_target === RegistrationResponse::LOCAL_HERO && $work->settled_at === null
            && config('services.hero.base_url') === $work->hero_target
            && filter_var($recipient, FILTER_VALIDATE_EMAIL) && str_ends_with(strtolower($recipient), '.test')
            && ($smtp['host'] ?? null) === self::HOST && ($smtp['scheme'] ?? null) === 'smtps'
            && (string) ($smtp['port'] ?? '') === '1025' && blank($smtp['url'] ?? null)
            && is_string($smtp['username'] ?? null) && filled($smtp['username']) && $smtp['username'] !== '0'
            && is_string($smtp['password'] ?? null) && filled($smtp['password']);
    }

    /** A fresh SMTP transport avoids global recipient overrides, tracking and application mail listeners. */
    public function send(RegistrationResponse $work, string $recipient, string $subject, string $html, string $id, ?string $expiry): string
    {
        if (! self::permits($work, $recipient) || $work->hero_payload['email_address'] !== $recipient) {
            return 'held';
        }

        try {
            $email = (new Email)
                ->from(new Address(RegistrationConfirmation::FROM_AND_REPLY_TO, RegistrationConfirmation::SENDER_NAME))
                ->replyTo(RegistrationConfirmation::FROM_AND_REPLY_TO)->to($recipient)->subject($subject)->html($html);
            $email->getHeaders()->addIdHeader('Message-ID', $id.'@tabletopgaymers.org');
            // If the link expired during rendering, no transmission occurred. Reevaluate under lock.
            if ($expiry !== null && $expiry <= now('UTC')->toISOString()) {
                return 'temporary';
            }
            $this->deliver($email);

            return 'accepted';
        } catch (UnexpectedResponseException $exception) {
            return match (intdiv($exception->getCode(), 100)) {
                4 => 'temporary',
                5 => 'held',
                default => 'uncertain',
            };
        } catch (Throwable) {
            // Never log the SMTP exchange or infer non-delivery from a timeout.
            return 'uncertain';
        }
    }

    protected function deliver(Email $email): void
    {
        if (! app()->environment('local')) {
            throw new LogicException('Tests require a fake transport.');
        }

        $smtp = new class(self::HOST, 1025, true) extends EsmtpTransport
        {
            public function executeCommand(string $command, array $codes): string
            {
                // Symfony normally continues without authentication if the server omits AUTH.
                if (str_starts_with($command, 'MAIL FROM') && ! isset($this->getCapabilities()['AUTH'])) {
                    throw new LogicException('Authenticated capture required.');
                }

                return parent::executeCommand($command, $codes);
            }
        };
        $smtp->setUsername(config('mail.mailers.smtp.username'))->setPassword(config('mail.mailers.smtp.password'));
        $smtp->getStream()->setTimeout(5);
        $smtp->send($email);
    }
}
