<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class TurnstileVerification
{
    public const REGISTRATION_ACTION = 'register';

    /** Test mode skips the challenge across rendering, validation, and verification. */
    public function isTestMode(): bool
    {
        return ! app()->environment('stage') && config('services.turnstile.test_mode') === true;
    }

    public function isReady(): bool
    {
        return filled(config('services.turnstile.site_key'))
            && filled(config('services.turnstile.secret_key'));
    }

    public function verify(?string $token): void
    {
        if ($this->isTestMode()) {
            return;
        }

        $result = null;

        if ($token !== null && $this->isReady()) {
            try {
                $response = Http::asForm()->connectTimeout(2)->timeout(5)
                    ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                        'secret' => config('services.turnstile.secret_key'),
                        'response' => $token,
                    ]);
                $result = $response->successful() ? $response->json() : null;
            } catch (ConnectionException) {
                // The visitor can retry the submission with a fresh challenge.
            }
        }

        if (($result['success'] ?? null) === true
            && ($result['action'] ?? null) === self::REGISTRATION_ACTION
            && (app()->environment('local', 'testing')
                || ($result['hostname'] ?? '') === parse_url(config('app.url'), PHP_URL_HOST))) {
            return;
        }

        $unavailable = ! is_bool($result['success'] ?? null)
            || in_array('internal-error', (array) ($result['error-codes'] ?? []), true)
            || in_array('invalid-input-secret', (array) ($result['error-codes'] ?? []), true);

        throw ValidationException::withMessages([
            'cf-turnstile-response' => $unavailable
                ? 'The security check is temporarily unavailable. Please try again.'
                : 'The security check did not pass. Complete the new check and try again.',
        ])->redirectTo(route('registrations.create'));
    }
}
