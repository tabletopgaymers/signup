<?php

namespace App\Support;

use App\Models\Registration;
use App\Models\RegistrationResponse;
use LogicException;

final class RegistrationConfirmation
{
    public const SUBJECT = 'Your Ribbon is Registered!';

    public const FOLLOW_UP_SUBJECT = 'Your next step in Tabletop Gaymers Hero';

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

        return self::body($response, $registration->newsletter ? ($newsletter ?? $registration->newsletterInstruction()) : null,
            $hero, $linkUsable, false);
    }

    /** SendRegistrationMessage freezes these inputs under lock after a fresh check of any personal link. */
    public static function body(RegistrationResponse $response, ?string $newsletter, ?array $hero, bool $linkUsable, bool $followUp): string
    {
        $payload = $response->hero_payload;
        $status = $hero['hero_status'] ?? null;
        $xp = $hero['xp_status'] ?? null;
        $link = $linkUsable && $hero !== null && HeroLink::matches($hero, $response->hero_target)
            && $hero['next_step_expires_at'] > now('UTC')->toISOString() ? $hero['next_step_url'] : null;
        $complete = $status === 'registration_complete'
            && ($hero['next_step_url'] ?? null) === null && ($hero['next_step_expires_at'] ?? null) === null;
        $confirmed = ($hero['dry_run'] ?? false) === false && ($complete || $link !== null)
            && in_array($xp, ['recorded', 'already_recorded'], true);

        return view('registrations.confirmation', [
            'firstName' => $payload['first_name'],
            'giveaway' => $response->giveaway_event_name,
            'newsletter' => $newsletter,
            'followUp' => $followUp,
            'heroOrigin' => $response->hero_target,
            'eventName' => $payload['event_id'] === 0 ? null : $payload['event_name'],
            'heroStatus' => $confirmed ? $status : null,
            'xp' => $confirmed ? $xp : null,
            'link' => $confirmed ? $link : null,
        ])->render();
    }
}
