<?php

namespace App\Services;

use Laravel\Socialite\Two\InvalidStateException;
use SocialiteProviders\Microsoft\Provider;
use stdClass;

/** Redeem a session-bound code and use the adapter's verified ID token as the sole identity source. */
class StaffMicrosoftProvider extends Provider
{
    public function verifiedClaims(): ?stdClass
    {
        if ($this->hasInvalidState()) {
            throw new InvalidStateException;
        }

        $code = $this->getCode();
        $verifier = $this->request->session()->get('code_verifier');
        if (! is_string($code) || $code === '' || ! is_string($verifier) || $verifier === '') {
            throw new InvalidStateException;
        }

        // No Graph call is needed. The adapter validates the ID token signature, issuer and expiry.
        $this->credentialsResponseBody = $this->getAccessTokenResponse($code);

        return $this->getClaims();
    }
}
