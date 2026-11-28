<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function manageConventionManagers(User $actor): bool
    {
        return $actor->isConventionManager();
    }

    public function changeConventionManager(User $actor, User $target): bool
    {
        return $this->manageConventionManagers($actor)
            && ! $actor->is($target)
            && $target->isOfficer()
            && (! $actor->isMicrosoftTestUser() || $target->isMicrosoftTestUser())
            && ! $target->isFixedAdministrator();
    }
}
