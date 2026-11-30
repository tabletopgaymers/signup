<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MicrosoftGraphMail
{
    /** Send once through the dedicated mailbox. Never retry an ambiguous send request inside the adapter. */
    public function send(string $recipient, string $subject, string $html): array
    {
        $settings = config('winner-mail.graph');
        $mailbox = $settings['mailbox'];
        $testRecipient = $settings['test_recipient'];
        if (! filter_var($mailbox, FILTER_VALIDATE_EMAIL)
            || ! Str::isUuid($settings['tenant_id'] ?? '')
            || ! Str::isUuid($settings['client_id'] ?? '')
            || ! filled($settings['client_secret'])
            || ((! app()->environment('production') || filled($testRecipient)) && ! filter_var($testRecipient, FILTER_VALIDATE_EMAIL))) {
            return ['outcome' => 'failed'];
        }

        $http = Http::connectTimeout(4)->timeout(10)->withoutRedirecting()->acceptJson();
        try {
            $token = $http->asForm()->post('https://login.microsoftonline.com/'.$settings['tenant_id'].'/oauth2/v2.0/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $settings['client_id'],
                'client_secret' => $settings['client_secret'],
                'scope' => 'https://graph.microsoft.com/.default',
            ]);
        } catch (ConnectionException) {
            return ['outcome' => 'temporary'];
        }

        $accessToken = $token->json('access_token');
        if (! $token->successful() || ! is_string($accessToken) || $accessToken === '') {
            return $this->result($token, $token->status() === 429 || $token->serverError() ? 'temporary' : 'failed');
        }

        try {
            $response = Http::connectTimeout(4)->timeout(10)->withoutRedirecting()->acceptJson()->withToken($accessToken)
                ->post('https://graph.microsoft.com/v1.0/users/'.rawurlencode($mailbox).'/sendMail', [
                    'message' => [
                        'subject' => $subject,
                        'body' => ['contentType' => 'HTML', 'content' => $html],
                        'toRecipients' => [['emailAddress' => ['address' => filled($testRecipient) ? $testRecipient : $recipient]]],
                        'replyTo' => [['emailAddress' => ['address' => $mailbox]]],
                    ],
                ]);
        } catch (ConnectionException) {
            return ['outcome' => 'uncertain'];
        }

        return $this->result($response, match (true) {
            $response->status() === 202 => 'accepted',
            $response->status() === 429 => 'temporary',
            $response->status() === 503 && in_array($response->json('error.code'), ['ErrorServerBusy', 'ServiceUnavailable'], true) => 'temporary',
            $response->clientError() && $response->status() !== 408 => 'failed',
            default => 'uncertain',
        });
    }

    private function result(Response $response, string $outcome): array
    {
        $correlation = $response->header('request-id');

        return [
            'outcome' => $outcome,
            'status' => $response->status(),
            'correlation' => Str::isUuid($correlation) ? $correlation : null,
            'delay' => $outcome === 'temporary' ? $this->retryAfter($response->header('Retry-After')) : null,
        ];
    }

    private function retryAfter(string $value): ?int
    {
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));

        return $date && $date->format('D, d M Y H:i:s \G\M\T') === $value
            ? max(0, $date->getTimestamp() - now()->timestamp)
            : null;
    }
}
