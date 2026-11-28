<?php

namespace App\Policies;

use App\Models\User;

class EventPolicy
{
    public function draw(User $user): bool
    {
        return $user->isOfficer();
    }

    public function manage(User $user): bool
    {
        return $user->isConventionManager();
    }
}
