<?php

namespace App\Policies;

use App\Models\User;

class RegistrationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isOfficer();
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user);
    }
}
