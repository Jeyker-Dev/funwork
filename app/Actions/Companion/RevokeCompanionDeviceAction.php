<?php

namespace App\Actions\Companion;

use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RevokeCompanionDeviceAction
{
    public function __invoke(User $user, CompanionDevice $device): void
    {
        Gate::forUser($user)->authorize('revoke', $device);

        $device->revoke();
    }
}
