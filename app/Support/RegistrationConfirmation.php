<?php

namespace App\Support;

use App\Models\Registration;
use App\Models\RegistrationResponse;
use Illuminate\Support\Str;
use LogicException;

final class RegistrationConfirmation
{
    public const SUBJECT = 'Your Ribbon is Registered!';

    public const SENDER_NAME = 'Tabletop Gaymers Hero';

    public const FROM_AND_REPLY_TO = 'hero@tabletopgaymers.org';

    /**
     * Render a private capture without a transport or public route. The caller supplies synthetic outcomes
     * and the separate link-status result. Never decrypt a capture copied from a different environment.
     */
    public static function render(Registration $registration, ?string $newsletter = null, ?array $hero = null, bool $linkUsable = false): string
    {
        $response = $registration->response;
        if (! RegistrationResponse::captureEnabled() || $response?->origin !== app()->environment()
            || $response->hero_target !== RegistrationResponse::LOCAL_HERO || $response->transport !== 'capture-only') {
            throw new LogicException('A local registration capture is required.');
        }

        $payload = $response->hero_payload;
        $status = $hero['hero_status'] ?? null;
        $xp = $hero['xp_status'] ?? null;
        $link = $linkUsable && $hero !== null ? self::checkedLink($hero) : null;
        $complete = $status === 'registration_complete'
            && ($hero['next_step_url'] ?? null) === null && ($hero['next_step_expires_at'] ?? null) === null;
        $confirmed = ($hero['dry_run'] ?? false) === false && ($complete || $link !== null)
            && in_array($xp, ['recorded', 'already_recorded'], true);

        return view('registrations.confirmation', [
            'firstName' => $payload['first_name'],
            'giveaway' => $response->giveaway_event_name,
            'newsletter' => $registration->newsletter ? ($newsletter ?? 'held') : null,
            'heroOrigin' => $response->hero_target,
            'eventName' => $payload['event_id'] === 0 ? null : $payload['event_name'],
            'heroStatus' => $confirmed ? $status : null,
            'xp' => $confirmed ? $xp : null,
            'link' => $confirmed ? $link : null,
        ])->render();
    }

    private static function checkedLink(array $hero): ?string
    {
        $path = match ($hero['hero_status'] ?? null) {
            'invitation_ready' => '/invitations/',
            'registration_required' => '/onboarding/',
            default => null,
        };
        $url = $hero['next_step_url'] ?? null;
        $expiry = $hero['next_step_expires_at'] ?? null;
        $prefix = RegistrationResponse::LOCAL_HERO.$path;
        if ($path === null || ! is_string($url) || ! str_starts_with($url, $prefix)
            || ! Str::isUuid(substr($url, strlen($prefix))) || ! is_string($expiry)
            || ! validator(['expiry' => $expiry], ['expiry' => 'date_format:Y-m-d\TH:i:s.u\Z'])->passes()
            || $expiry <= now('UTC')->toISOString()) {
            return null;
        }

        return $url;
    }
}
