<?php

namespace App\Policies;

use App\Models\CompanionDevice;
use App\Models\User;

class CompanionDevicePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CompanionDevice $companionDevice): bool
    {
        return $companionDevice->user_id === $user->id;
    }

    public function createJob(User $user, CompanionDevice $companionDevice): bool
    {
        return $companionDevice->user_id === $user->id;
    }

    public function revoke(User $user, CompanionDevice $companionDevice): bool
    {
        return $companionDevice->user_id === $user->id;
    }

    public function delete(User $user, CompanionDevice $companionDevice): bool
    {
        return $companionDevice->user_id === $user->id;
    }
}
