<?php

namespace App\Services;

use App\Models\RegistrationResponse;
use App\Support\HeroLink;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class HeroClient
{
    private const PATH = '/api/v1/ribbon-registrations';

    /** A retry must use the saved target, UUID and payload. Never promote a preview or capture to live work. */
    public function register(RegistrationResponse $work): HeroResult
    {
        if (! $this->ready($work)) {
            return new HeroResult(HeroError::Blocked);
        }

        try {
            $payload = $work->hero_payload;
        } catch (DecryptException) {
            return new HeroResult(HeroError::InvalidRequest);
        }

        if (! is_array($payload) || ! $this->validInput($payload) || $payload['event_id'] !== $work->hero_event_id
            || (array_key_exists('dry_run', $payload) && $payload['dry_run'] !== false)) {
            return new HeroResult(HeroError::InvalidRequest);
        }

        return $this->post($work->hero_request_id, $payload);
    }

    /** A preview always gets its own ID and can return planned fields only. */
    public function dryRun(array $fields): HeroResult
    {
        if (! app()->environment('local', 'testing') || ! $this->ready()) {
            return new HeroResult(HeroError::Blocked);
        }
        if (array_key_exists('dry_run', $fields) || ! $this->validInput($fields)) {
            return new HeroResult(HeroError::InvalidRequest);
        }

        return $this->post((string) Str::uuid(), $fields + ['dry_run' => true]);
    }

    /** Check the original request without transmitting the personal URL or repeating the award request. */
    public function linkStatus(RegistrationResponse $work): HeroResult
    {
        if (! $this->ready($work)) {
            return new HeroResult(HeroError::Blocked);
        }
        if (! app()->environment('production')) {
            try {
                $email = $work->hero_payload['email_address'] ?? null;
            } catch (DecryptException) {
                return new HeroResult(HeroError::InvalidRequest);
            }
            if (! is_string($email) || ! str_ends_with(strtolower($email), '.test')) {
                return new HeroResult(HeroError::Blocked);
            }
        }

        return $this->post($work->hero_request_id, null);
    }

    /** Dispatch and workers must verify the target before reading a stored payload. */
    public function ready(?RegistrationResponse $work = null): bool
    {
        $key = config('services.hero.api_key');

        return $this->matchesTarget($work) && config('services.hero.enabled') === true
            && is_string($key) && preg_match('/\A[!-~]+\z/', $key);
    }

    /** The queue can retain a pinned ID during a credential outage. Only ready() permits HTTP. */
    public function matchesTarget(?RegistrationResponse $work = null): bool
    {
        $origin = RegistrationResponse::heroTarget();
        $transport = RegistrationResponse::mailTransport();
        // Workers have no browser host. Check the configured Signup origin on both Hero and mail handoffs.
        $signup = match (app()->environment()) {
            'local', 'testing' => 'https://tg-signup.test',
            'production' => 'https://signup.tabletopgaymers.org',
            default => null,
        };
        if ($origin === null || config('app.url') !== $signup || config('services.hero.base_url') !== $origin
            || config('services.registration_mail.transport') !== $transport
            || (app()->environment('production') && ! RegistrationMail::enabled())) {
            return false;
        }

        return $work === null || ($work->origin === app()->environment() && $work->hero_target === $origin
            && $work->transport === $transport && Str::isUuid($work->hero_request_id));
    }

    private function validInput(array $input): bool
    {
        if (! app()->environment('production') && (! is_string($input['email_address'] ?? null)
            || ! str_ends_with(strtolower($input['email_address']), '.test'))) {
            return false;
        }

        return validator(['request' => $input], [
            'request' => 'array:email_address,first_name,last_name,event_id,event_name,accepted_at,dry_run',
            'request.email_address' => 'required|string|email:rfc',
            'request.first_name' => 'required|string',
            'request.last_name' => 'required|string',
            'request.event_name' => 'required|string',
        ])->passes() && is_int($input['event_id'] ?? null) && $input['event_id'] >= 0
            && HeroLink::timestamp($input['accepted_at'] ?? null);
    }

    private function post(string $id, ?array $payload): HeroResult
    {
        $origin = config('services.hero.base_url');
        $url = $origin.self::PATH;
        try {
            $http = Http::withToken(config('services.hero.api_key'))->withHeaders(['TG-Request-Id' => $id])
                ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
            if (app()->environment('testing')) {
                // Even a global stray-request exception must not let a test reach Herd.
                $http->preventStrayRequests()->allowStrayRequests([]);
            }
            $response = $payload === null
                ? $http->withBody('{}')->post($url.'/link-status')
                : $http->post($url, $payload);
        } catch (StrayRequestException) {
            return new HeroResult(HeroError::Blocked);
        } catch (ConnectionException) {
            return new HeroResult(HeroError::Connection);
        }

        $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
        $echo = $response->header('TG-Request-Id');
        if ($echo !== $id && ($echo !== '' || $response->ok() || $type === 'application/problem+json')) {
            return new HeroResult(HeroError::Malformed, $response->status());
        }
        if (! $response->ok()) {
            return $this->problem($response, $type);
        }

        $body = $response->json();
        // Success objects are flat. Count names before decoding can silently collapse duplicate fields.
        if ($type !== 'application/json'
            || ! preg_match('/(?:^|,)\s*no-store\s*(?:,|$)/i', $response->header('Cache-Control'))
            || ! is_array($body) || preg_match_all('/"\s*:/', $response->body()) !== count($body)
            || ! $this->validReply($body, $origin, $payload)) {
            return new HeroResult(HeroError::Malformed, 200);
        }

        return new HeroResult(null, 200, data: $body);
    }

    private function validReply(array $body, string $origin, ?array $payload): bool
    {
        if ($payload === null) {
            return count($body) === 1 && is_bool($body['usable'] ?? null);
        }

        $preview = $payload['dry_run'] ?? false;
        $prefix = $preview ? 'planned_' : '';
        $status = $body[$prefix.'hero_status'] ?? null;
        if (count($body) !== ($preview ? 5 : 4) || ($preview && ($body['dry_run'] ?? null) !== true)
            || ! in_array($status, ['registration_complete', 'registration_required', 'invitation_ready'], true)
            || ! in_array($body[$prefix.'xp_status'] ?? null, ['recorded', 'already_recorded'], true)
            || ! array_key_exists('next_step_url', $body) || ! array_key_exists('next_step_expires_at', $body)) {
            return false;
        }

        return $preview || $status === 'registration_complete'
            ? $body['next_step_url'] === null && $body['next_step_expires_at'] === null
            : HeroLink::matches($body, $origin);
    }

    private function problem(Response $response, string $type): HeroResult
    {
        $status = $response->status();
        $error = match ($status) {
            400 => HeroError::InvalidRequest,
            401 => HeroError::InvalidKey,
            409 => $response->json('code') === 'reconciliation_required' ? HeroError::Reconcile : HeroError::Conflict,
            415 => HeroError::Unsupported,
            429 => HeroError::RateLimited,
            default => $response->serverError() ? HeroError::Unavailable : HeroError::Malformed,
        };
        // Gateways may return plain 429/5xx responses. Never carry their content into retries or logs.
        if ((! $error->retryable() || $type === 'application/problem+json')
            && ($type !== 'application/problem+json' || $response->json('status') !== $status || $response->json('code') !== $error->value)) {
            $error = HeroError::Malformed;
        }

        $retry = trim($response->header('Retry-After'));
        $seconds = ctype_digit($retry) ? (int) $retry : max(0, (int) strtotime($retry) - now()->timestamp);

        return new HeroResult($error, $status, $error->retryable() ? $seconds : null);
    }
}
