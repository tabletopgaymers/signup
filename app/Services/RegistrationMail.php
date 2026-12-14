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

    /** Public cutover is independent of provider credentials and transient worker configuration. */
    public static function enrolled(): bool
    {
        return config('services.registration_mail.enabled') === true
            && (app()->environment('production') || (app()->environment('local', 'testing')
                && config('services.hero.work_enabled') === true && config('services.hero.capture_enabled') === false));
    }

    public static function enabled(): bool
    {
        return self::enrolled() && config('services.hero.work_enabled') === true
            && config('services.hero.capture_enabled') === false
            && config('services.registration_mail.transport') === RegistrationResponse::mailTransport()
            && config('services.hero.base_url') === RegistrationResponse::heroTarget();
    }

    /** Keep form acceptance, worker handoff and recovery on the same address rules. */
    public static function acceptsAddress(string $recipient): bool
    {
        return filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false
            && (app()->environment('production') || str_ends_with(strtolower($recipient), '.test'));
    }

    public static function permits(RegistrationResponse $work, string $recipient): bool
    {
        if (! self::enabled() || ! app(HeroClient::class)->matchesTarget($work) || $work->settled_at !== null
            || ! self::acceptsAddress($recipient)) {
            return false;
        }
        if (app()->environment('production')) {
            return RegistrationGraphMail::configured();
        }
        $smtp = config('mail.mailers.smtp');

        return ($smtp['host'] ?? null) === self::HOST && ($smtp['scheme'] ?? null) === 'smtps'
            && (string) ($smtp['port'] ?? '') === '1025' && blank($smtp['url'] ?? null)
            && is_string($smtp['username'] ?? null) && filled($smtp['username']) && $smtp['username'] !== '0'
            && is_string($smtp['password'] ?? null) && filled($smtp['password']);
    }

    /** Return a disposition and, for confirmed throttling, the provider's minimum delay. */
    public function handoff(RegistrationResponse $work, string $recipient, string $subject, string $html, string $id, ?string $expiry): array
    {
        if (! self::permits($work, $recipient) || ($work->hero_payload['email_address'] ?? null) !== $recipient) {
            return ['outcome' => 'held'];
        }

        return $work->transport === 'graph'
            ? app(RegistrationGraphMail::class)->send($work, $recipient, $subject, $html, $id, $expiry)
            : ['outcome' => $this->smtp($recipient, $subject, $html, $id, $expiry)];
    }

    /** A fresh SMTP transport avoids global recipient overrides, tracking and application mail listeners. */
    private function smtp(string $recipient, string $subject, string $html, string $id, ?string $expiry): string
    {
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
