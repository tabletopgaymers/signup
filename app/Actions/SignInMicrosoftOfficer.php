<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Str;
use stdClass;

class SignInMicrosoftOfficer
{
    /** Accept claims only from the verified ID token and the nonce issued with this login attempt. */
    public function handle(?stdClass $claims, string $nonce): ?User
    {
        $tenant = strtolower((string) config('services.microsoft.tenant'));
        $clientId = config('services.microsoft.client_id');
        $tokenTenant = $claims->tid ?? null;
        $objectId = $claims->oid ?? null;
        $tokenNonce = $claims->nonce ?? null;

        // Entra may represent the member value as a number or a string. Reject all coercions.
        if (! is_string($clientId) || ! Str::isUuid($clientId)
            || ($claims->aud ?? null) !== $clientId
            || ! Str::isUuid($tenant) || ! is_string($tokenTenant) || strtolower($tokenTenant) !== $tenant
            || ! is_string($objectId) || ! Str::isUuid($objectId)
            || ! in_array($claims->acct ?? null, [0, '0'], true)
            || $nonce === '' || ! is_string($tokenNonce) || ! hash_equals($nonce, $tokenNonce)) {
            return null;
        }

        $email = null;
        foreach ([$claims->email ?? null, $claims->preferred_username ?? null] as $candidate) {
            if (is_string($candidate) && strlen($candidate) <= 255 && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $email = $candidate;
                break;
            }
        }

        $name = is_string($claims->name ?? null) ? trim($claims->name) : '';
        $profile = ['name' => $name !== '' ? mb_substr($name, 0, 255) : 'TG Officer', 'email' => $email];
        $user = User::firstOrCreate([
            'microsoft_tenant_id' => $tenant,
            'microsoft_object_id' => strtolower($objectId),
        ], $profile);
        $user->fill($profile)->save();

        return $user;
    }
}
