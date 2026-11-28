<?php

namespace App\Actions;

use App\Models\ConventionManagerChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ChangeConventionManager
{
    public function handle(User $actor, User $target, bool $granted): bool
    {
        return DB::transaction(function () use ($actor, $target, $granted): bool {
            // Lock both rows in the same order, then recheck the actor's current authority.
            $users = User::whereKey([$actor->getKey(), $target->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actor->getKey());
            $target = $users->get($target->getKey());
            abort_if($actor === null || $target === null, 404);
            Gate::forUser($actor)->authorize('changeConventionManager', $target);

            if ($target->is_convention_manager === $granted) {
                return false;
            }

            $target->is_convention_manager = $granted;
            $target->save();

            ConventionManagerChange::create([
                'target_user_id' => $target->getKey(),
                'acting_user_id' => $actor->getKey(),
                'granted' => $granted,
                'changed_at' => now('UTC'),
            ]);

            return true;
        }, attempts: 3);
    }
}
