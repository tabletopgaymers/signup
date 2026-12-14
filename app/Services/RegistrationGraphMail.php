<?php

namespace App\Services;

use App\Models\RegistrationResponse;
use App\Support\RegistrationConfirmation;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Registration has its own mailbox and credentials. Winner recipient overrides never apply. */
final class RegistrationGraphMail
{
    public static function configured(): bool
    {
        $settings = config('services.registration_mail.graph');

        return app()->environment('production') && Str::isUuid($settings['tenant_id'] ?? '')
            && Str::isUuid($settings['client_id'] ?? '') && is_string($settings['client_secret'] ?? null)
            && filled($settings['client_secret']);
    }

    public function send(RegistrationResponse $work, string $recipient, string $subject, string $html, string $id, ?string $expiry): array
    {
        if (! self::configured() || ! RegistrationMail::permits($work, $recipient)
            || ($work->hero_payload['email_address'] ?? null) !== $recipient || ! Str::isUuid($id)) {
            return ['outcome' => 'held'];
        }

        $settings = config('services.registration_mail.graph');
        try {
            $token = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->acceptJson()->asForm()
                ->post('https://login.microsoftonline.com/'.$settings['tenant_id'].'/oauth2/v2.0/token', [
                    'grant_type' => 'client_credentials', 'scope' => 'https://graph.microsoft.com/.default',
                    'client_id' => $settings['client_id'], 'client_secret' => $settings['client_secret'],
                ]);
            if ($token->status() === 429 || $token->serverError() || $token->status() === 408) {
                return $this->temporary($token);
            }
            $access = $token->json('access_token');
            if (! $token->ok() || ! is_string($access) || blank($access)) {
                return ['outcome' => 'held'];
            }
        } catch (Throwable) {
            // Authentication alone cannot have sent a message.
            return ['outcome' => 'temporary'];
        }

        if (! RegistrationMail::permits($work, $recipient) || config('services.registration_mail.graph') !== $settings) {
            return ['outcome' => 'held'];
        }
        if ($expiry !== null && $expiry <= now('UTC')->toISOString()) {
            return ['outcome' => 'temporary'];
        }

        $mailbox = RegistrationConfirmation::FROM_AND_REPLY_TO;
        $sender = ['emailAddress' => ['name' => RegistrationConfirmation::SENDER_NAME, 'address' => $mailbox]];
        try {
            $response = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->acceptJson()->withToken($access)
                ->withHeaders(['client-request-id' => $id])
                ->post('https://graph.microsoft.com/v1.0/users/'.rawurlencode($mailbox).'/sendMail', [
                    'message' => [
                        'subject' => $subject,
                        'body' => ['contentType' => 'HTML', 'content' => $html],
                        'from' => $sender, 'replyTo' => [$sender],
                        'toRecipients' => [['emailAddress' => ['address' => $recipient]]],
                        'internetMessageHeaders' => [['name' => 'x-signup-correlation', 'value' => $id.'@tabletopgaymers.org']],
                    ],
                ]);

            return match (true) {
                $response->status() === 202 => ['outcome' => 'accepted'],
                $response->status() === 429,
                $response->status() === 503 && in_array($response->json('error.code'), ['ErrorServerBusy', 'ServiceUnavailable'], true)
                    => $this->temporary($response),
                $response->clientError() && $response->status() !== 408 => ['outcome' => 'held'],
                default => ['outcome' => 'uncertain'],
            };
        } catch (Throwable) {
            // The provider may already have accepted this exact correlation.
            return ['outcome' => 'uncertain'];
        }
    }

    private function temporary(Response $response): array
    {
        $retry = trim($response->header('Retry-After'));
        $delay = ctype_digit($retry) ? (int) $retry : max(0, (int) strtotime($retry) - now()->timestamp);

        return ['outcome' => 'temporary', 'delay' => $delay];
    }
}
