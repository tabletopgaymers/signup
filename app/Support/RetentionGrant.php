<?php

namespace App\Support;

use App\Models\User;

class RetentionGrant
{
    /** Each destructive action needs its own explicit officer grant and finite ranges. */
    public static function for(User $user, string $action): ?array
    {
        $grant = config('retention.'.$action.'.'.$user->id);
        if (! $user->isOfficer() || ! is_array($grant) || ! self::validRange($grant['registrations'] ?? null)
            || ($action === 'retire' && ! self::validRange($grant['events'] ?? null))) {
            return null;
        }

        return $grant;
    }

    /** Settlement requires an additional grant bounded by notification ID. */
    public static function maySettle(User $actor, int $notificationId): bool
    {
        $range = config('retention.settle_uncertain.'.$actor->id.'.notifications');

        return self::validRange($range) && self::includes($range, $notificationId);
    }

    public static function includes(array $range, int $id): bool
    {
        return $id >= $range[0] && $id <= $range[1];
    }

    private static function validRange(mixed $range): bool
    {
        return is_array($range) && array_is_list($range) && count($range) === 2
            && is_int($range[0]) && is_int($range[1]) && $range[0] > 0 && $range[0] <= $range[1];
    }
}
