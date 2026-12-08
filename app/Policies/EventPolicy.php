<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\User;
use App\Models\WinnerNotification;
use App\Support\RetentionGrant;

class EventPolicy
{
    public function draw(User $user): bool
    {
        return $user->isOfficer();
    }

    public function retire(User $user, Event $event): bool
    {
        $grant = RetentionGrant::for($user, 'retire');

        return $grant !== null && RetentionGrant::includes($grant['events'], $event->id);
    }

    public function settleRetirement(User $user, Event $event, WinnerNotification $notification): bool
    {
        return $this->retire($user, $event) && RetentionGrant::maySettle($user, $notification->id)
            && $event->retired_at !== null && $notification->winner?->event_id === $event->id;
    }

    public function manage(User $user): bool
    {
        return $user->isConventionManager();
    }
}
