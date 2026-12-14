<?php

namespace App\Policies;

use App\Models\User;
use App\Services\RegistrationMail;
use App\Support\RetentionGrant;

class RegistrationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOfficer();
    }

    public function recoverHero(User $user): bool
    {
        return $user->isOfficer() && (app()->environment('local', 'testing')
            || (app()->environment('production') && RegistrationMail::enrolled()));
    }

    public function prune(User $user): bool
    {
        return RetentionGrant::for($user, 'prune') !== null;
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user);
    }
}
