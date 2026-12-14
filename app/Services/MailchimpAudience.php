<?php

namespace App\Services;

use App\Models\Registration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MailchimpAudience
{
    /** Pin queued work to its configured datacenter and audience, independent of credential rotation. */
    public static function targetKey(): ?string
    {
        $prefix = config('services.mailchimp.server_prefix');
        $audience = config('services.mailchimp.audience_id');

        return is_string($prefix) && preg_match('/\Aus[0-9]+\z/', $prefix)
            && is_string($audience) && preg_match('/\A[a-zA-Z0-9]+\z/', $audience)
                ? hash('sha256', $prefix.':'.$audience)
                : null;
    }

    /** A matching member ends work. Checking the parent audience is only necessary before a possible create. */
    public function lookup(Registration $registration, bool $verifyAbsence = true): array
    {
        if (! $this->configured()) {
            return ['outcome' => 'configuration'];
        }

        $audience = config('services.mailchimp.audience_id');
        $hash = md5($registration->email_key);
        $member = $this->request('GET', "lists/{$audience}/members/{$hash}", ['fields' => 'id,email_address,list_id,status']);
        if ($member?->ok()) {
            return $this->memberOutcome($member, $registration, created: false);
        }

        // Mailchimp also returns 404 for an invalid audience or path. Require a provider
        // problem response and verify the parent audience before treating the member as absent.
        if ($member?->status() !== 404 || $member->json('status') !== 404 || $member->json('title') !== 'Resource Not Found') {
            return $this->failure($member, 'member_lookup');
        }
        if (! $verifyAbsence) {
            return ['outcome' => 'absent', 'status' => 404];
        }
        $list = $this->request('GET', "lists/{$audience}", ['fields' => 'id,name']);
        if (! $list?->ok()) {
            return $this->failure($list, 'audience_lookup');
        }

        $matches = $list->json('id') === $audience
            && $list->json('name') === config('services.mailchimp.audience_name');

        return ['outcome' => $matches ? 'absent' : 'audience_mismatch', 'status' => $list->status()];
    }

    /** Call only after verified absence and rechecking the current registration under the claim. */
    public function createPending(Registration $registration): array
    {
        $audience = config('services.mailchimp.audience_id');
        $response = $this->request('POST', "lists/{$audience}/members", [
            'email_address' => $registration->email,
            'status' => 'pending',
            'merge_fields' => [
                config('services.mailchimp.first_name_tag') => $registration->first_name,
                config('services.mailchimp.last_name_tag') => $registration->last_name,
            ],
        ]);
        if ($response?->ok()) {
            $result = $this->memberOutcome($response, $registration, created: true);
            $result['ambiguous_create'] = $result['outcome'] === 'malformed_member';

            return $result;
        }
        if ($response?->status() === 400) {
            // Confirm the race with an exact read rather than relying on an unverified error title.
            if ($this->lookup($registration)['outcome'] === 'existing') {
                return ['outcome' => 'existing', 'status' => 400];
            }
        }

        $result = $this->failure($response, 'member_create');
        $result['ambiguous_create'] = $response === null || $response->serverError() || $response->successful();

        return $result;
    }

    private function configured(): bool
    {
        $key = config('services.mailchimp.api_key');
        $name = config('services.mailchimp.audience_name');
        $first = config('services.mailchimp.first_name_tag');
        $last = config('services.mailchimp.last_name_tag');

        return is_string($key) && trim($key) !== ''
            && self::targetKey() !== null
            && is_string($name) && trim($name) !== ''
            && is_string($first) && preg_match('/\A[A-Z0-9_]{1,10}\z/', $first)
            && is_string($last) && preg_match('/\A[A-Z0-9_]{1,10}\z/', $last)
            && $first !== $last;
    }

    private function request(string $method, string $path, array $data): ?Response
    {
        $prefix = config('services.mailchimp.server_prefix');
        try {
            return Http::withBasicAuth('signup', config('services.mailchimp.api_key'))->acceptJson()
                ->connectTimeout(2)->timeout(4)->withoutRedirecting()
                ->send($method, "https://{$prefix}.api.mailchimp.com/3.0/{$path}", [
                    $method === 'GET' ? 'query' : 'json' => $data,
                ]);
        } catch (ConnectionException) {
            return null;
        }
    }

    private function memberOutcome(Response $response, Registration $registration, bool $created): array
    {
        $status = $response->json('status');
        $email = $response->json('email_address');
        $list = $response->json('list_id');
        $hash = $response->json('id');
        if (! is_string($status) || trim($status) === '' || ! is_string($email) || ! is_string($list) || ! is_string($hash)) {
            return ['outcome' => 'malformed_member', 'status' => 200, 'retry' => 0];
        }
        if ($list !== config('services.mailchimp.audience_id')
            || Str::lower(trim($email)) !== $registration->email_key || $hash !== md5($registration->email_key)) {
            return ['outcome' => 'member_mismatch', 'status' => 200];
        }

        return [
            'outcome' => $created && $status === 'pending' ? 'confirmation_requested' : 'existing',
            'member_status' => in_array($status, ['pending', 'subscribed', 'unsubscribed', 'archived', 'cleaned', 'transactional'], true)
                ? $status : null,
            'status' => 200,
        ];
    }

    private function failure(?Response $response, string $outcome): array
    {
        $status = $response?->status();
        $result = ['outcome' => $outcome, 'status' => $status];
        $retryAfter = trim((string) $response?->header('Retry-After'));
        if ($status === null || $response->successful() || $status >= 500 || $status === 429
            || ($status === 403 && $retryAfter !== '' && $response->body() === '')) {
            $result['retry'] = ctype_digit($retryAfter) ? (int) $retryAfter : max(0, (int) strtotime($retryAfter) - now()->timestamp);
        }
        $requestId = $response?->header('X-Request-Id');
        if (is_string($requestId) && Str::isUuid($requestId)) {
            $result['request_id'] = $requestId;
        }

        return $result;
    }
}
