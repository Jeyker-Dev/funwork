<?php

namespace App\Actions\Companion;

use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class CreateCompanionPingJobAction
{
    public function __invoke(User $user, CompanionDevice $device): CompanionJob
    {
        Gate::forUser($user)->authorize('createJob', $device);

        if ($device->isRevoked()) {
            throw CompanionDeviceRevokedException::make();
        }

        return CompanionJob::query()->create([
            'companion_device_id' => $device->id,
            'user_id' => $user->id,
            'type' => CompanionJobType::Ping,
            'payload' => [
                'device_id' => $device->id,
            ],
            'status' => CompanionJobStatus::Pending,
            'expires_at' => now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS),
        ]);
    }
}
