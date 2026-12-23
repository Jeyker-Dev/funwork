<?php

namespace App\Actions\AiConversations;

use App\Actions\Companion\EnsureDeviceReadyForProjectAction;
use App\Enums\AgentKind;
use App\Enums\TaskStatus;
use App\Exceptions\AiConversations\MissingAiConnectionException;
use App\Exceptions\AiConversations\TaskDoesNotBelongToProjectException;
use App\Exceptions\Companion\InvalidAgentEffortException;
use App\Exceptions\Companion\InvalidAgentModelException;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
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
        AgentKind $agent = AgentKind::Antigravity,
        ?string $agentEffortId = null,
        ?Task $task = null,
    ): AiConversation {
        Gate::forUser($user)->authorize('create', [AiConversation::class, $project]);

        if ($task instanceof Task) {
            if ($task->project_id !== $project->id) {
                throw TaskDoesNotBelongToProjectException::make();
            }

            Gate::forUser($user)->authorize('view', $task);
        }

        $baseAttributes = [
            'user_id' => $user->id,
            'project_id' => $project->id,
            'task_id' => $task?->id,
            'title' => $task instanceof Task ? AiConversation::titleForTask($task) : null,
        ];

        return DB::transaction(function () use ($user, $project, $source, $agentModelId, $agent, $agentEffortId, $task, $baseAttributes): AiConversation {
            $conversation = $this->createConversation($user, $project, $source, $agentModelId, $agent, $agentEffortId, $baseAttributes);

            if ($task instanceof Task && $task->status === TaskStatus::Todo) {
                $task->changeStatus(TaskStatus::Planning);
            }

            return $conversation;
        });
    }

    /**
     * @param  array{user_id: int, project_id: int, task_id: ?int, title: ?string}  $baseAttributes
     */
    private function createConversation(
        User $user,
        Project $project,
        AiConnection|CompanionDevice|null $source,
        ?string $agentModelId,
        AgentKind $agent,
        ?string $agentEffortId,
        array $baseAttributes,
    ): AiConversation {
        if ($source instanceof CompanionDevice) {
            ($this->ensureDeviceReady)($user, $source, $project, $agent);

            if (
                $agentModelId !== null
                && (! $agent->supportsAskModels() || ! $source->hasAgentModel($agent->toCompanionAgentCli(), $agentModelId))
            ) {
                throw InvalidAgentModelException::notAvailableOnDevice();
            }

            if (
                $agentEffortId !== null
                && (! $agent->supportsAskEfforts() || ! $source->hasAgentEffort($agent->toCompanionAgentCli(), $agentEffortId))
            ) {
                throw InvalidAgentEffortException::notAvailableOnDevice();
            }

            return AiConversation::create([
                ...$baseAttributes,
                'ai_connection_id' => null,
                'companion_device_id' => $source->id,
                'companion_agent' => $agent->storedConversationAgent(),
                'agent_model_id' => $agent->supportsAskModels() ? $agentModelId : null,
                'agent_effort_id' => $agent->supportsAskEfforts() ? $agentEffortId : null,
            ]);
        }

        if ($source instanceof AiConnection) {
            Gate::forUser($user)->authorize('view', $source);

            return AiConversation::create([
                ...$baseAttributes,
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
                ...$baseAttributes,
                'ai_connection_id' => $connection->id,
                'companion_device_id' => null,
            ]);
        }

        foreach (AgentKind::cases() as $candidateAgent) {
            $cli = $candidateAgent->toCompanionAgentCli();
            $readyDevice = CompanionDevice::readyForProjectAndAgent(
                $user,
                $project,
                $cli,
            )->first(static fn (CompanionDevice $device): bool => $device->hasAskCapability($cli) && ! $device->isAgentSignedOut($cli));

            if ($readyDevice instanceof CompanionDevice) {
                return AiConversation::create([
                    ...$baseAttributes,
                    'ai_connection_id' => null,
                    'companion_device_id' => $readyDevice->id,
                    'companion_agent' => $candidateAgent->storedConversationAgent(),
                ]);
            }
        }

        throw MissingAiConnectionException::make();
    }
}
