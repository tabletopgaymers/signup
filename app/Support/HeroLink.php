<?php

namespace App\Support;

use Illuminate\Support\Str;

final class HeroLink
{
    /** Replay may return an expired link. Check its shape here, then require freshness and usability at delivery. */
    public static function matches(array $hero, string $origin): bool
    {
        $path = match ($hero['hero_status'] ?? null) {
            'invitation_ready' => '/invitations/',
            'registration_required' => '/onboarding/',
            default => null,
        };
        $url = $hero['next_step_url'] ?? null;
        $expiry = $hero['next_step_expires_at'] ?? null;
        $prefix = $origin.$path;

        return $path !== null && is_string($url) && str_starts_with($url, $prefix)
            && Str::isUuid(substr($url, strlen($prefix))) && self::timestamp($expiry);
    }

    public static function timestamp(mixed $value): bool
    {
        return is_string($value) && validator(['time' => $value], ['time' => 'required|date_format:Y-m-d\TH:i:s.u\Z'])->passes();
    }
}
