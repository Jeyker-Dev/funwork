<?php

namespace App\Actions\Companion;

use App\Enums\AgentKind;
use App\Exceptions\Companion\CompanionAgentMissingException;
use App\Exceptions\Companion\CompanionAgentSignedOutException;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Exceptions\Companion\ProjectNotLinkedToDeviceException;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class EnsureDeviceReadyForProjectAction
{
    public function __invoke(
        User $user,
        CompanionDevice $device,
        Project $project,
        AgentKind $agent = AgentKind::Antigravity,
    ): void {
        Gate::forUser($user)->authorize('createJob', $device);

        if ($device->isRevoked()) {
            throw CompanionDeviceRevokedException::make();
        }

        if (! $device->isOnline()) {
            throw CompanionDeviceOfflineException::make();
        }

        if (! $device->hasLinkedProject($project)) {
            throw ProjectNotLinkedToDeviceException::make();
        }

        $cli = $agent->toCompanionAgentCli();

        if (! $device->hasAskCapability($cli)) {
            throw CompanionAgentMissingException::forAgent($agent);
        }

        if ($device->isAgentSignedOut($cli)) {
            throw CompanionAgentSignedOutException::forAgent($agent);
        }
    }
}
