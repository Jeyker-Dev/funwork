<?php

namespace App\Actions\AiConversations;

use App\Actions\Companion\EnsureDeviceReadyForProjectAction;
use App\Enums\CompanionAgentCli;
use App\Exceptions\AiConversations\MissingAiConnectionException;
use App\Exceptions\Companion\InvalidAgentModelException;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class StartAiConversationAction
{
    public function __construct(
        private readonly EnsureDeviceReadyForProjectAction $ensureDeviceReady,
    ) {}

    public function __invoke(
        User $user,
        Project $project,
        AiConnection|CompanionDevice|null $source = null,
        ?string $agentModelId = null,
    ): AiConversation {
        Gate::forUser($user)->authorize('create', [AiConversation::class, $project]);

        if ($source instanceof CompanionDevice) {
            ($this->ensureDeviceReady)($user, $source, $project);

            if ($agentModelId !== null && ! $source->hasAgentModel(CompanionAgentCli::Antigravity, $agentModelId)) {
                throw InvalidAgentModelException::notAvailableOnDevice();
            }

            return AiConversation::create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'ai_connection_id' => null,
                'companion_device_id' => $source->id,
                'agent_model_id' => $agentModelId,
            ]);
        }

        if ($source instanceof AiConnection) {
            Gate::forUser($user)->authorize('view', $source);

            return AiConversation::create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'ai_connection_id' => $source->id,
                'companion_device_id' => null,
            ]);
        }

        $connection = $user->aiConnections()
            ->where('is_default', true)
            ->first()
            ?? $user->aiConnections()->latest('id')->first();

        if ($connection instanceof AiConnection) {
            return AiConversation::create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'ai_connection_id' => $connection->id,
                'companion_device_id' => null,
            ]);
        }

        $readyDevice = CompanionDevice::readyForProjectAndAgent(
            $user,
            $project,
            CompanionAgentCli::Antigravity,
        )->first();

        if ($readyDevice instanceof CompanionDevice) {
            return AiConversation::create([
                'user_id' => $user->id,
                'project_id' => $project->id,
                'ai_connection_id' => null,
                'companion_device_id' => $readyDevice->id,
            ]);
        }

        throw MissingAiConnectionException::make();
    }
}
