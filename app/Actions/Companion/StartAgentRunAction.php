<?php

namespace App\Actions\Companion;

use App\Actions\RunBriefs\SnapshotRunBriefAction;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Enums\RunBriefStatus;
use App\Enums\TaskStatus;
use App\Exceptions\Companion\CompanionAgentMissingException;
use App\Exceptions\Companion\CompanionAgentSignedOutException;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Exceptions\Companion\DeviceAlreadyHasActiveRunException;
use App\Exceptions\Companion\ProjectNotLinkedToDeviceException;
use App\Exceptions\RunBriefs\RunBriefNotConfirmedException;
use App\Exceptions\RunBriefs\RunBriefTaskMismatchException;
use App\Exceptions\Tasks\TaskPlanNotConfirmedException;
use App\Models\AgentRun;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class StartAgentRunAction
{
    public function __construct(
        private readonly SnapshotRunBriefAction $snapshotRunBrief,
    ) {}

    public function __invoke(
        User $user,
        Task $task,
        CompanionDevice $device,
        AgentKind $agent,
        ?RunBrief $runBrief = null,
    ): AgentRun {
        Gate::forUser($user)->authorize('view', $task);
        Gate::forUser($user)->authorize('createJob', $device);

        if ($runBrief instanceof RunBrief) {
            $runBrief->loadMissing('conversation.project');
            Gate::forUser($user)->authorize('view', $runBrief->conversation);

            if ($runBrief->status !== RunBriefStatus::Confirmed) {
                throw RunBriefNotConfirmedException::make();
            }

            if ($runBrief->task_id !== $task->id) {
                throw RunBriefTaskMismatchException::make();
            }
        }

        if (! $task->hasConfirmedPlan()) {
            throw TaskPlanNotConfirmedException::make();
        }

        $task->loadMissing('project');

        if ($device->isRevoked()) {
            throw CompanionDeviceRevokedException::make();
        }

        if (! $device->isOnline()) {
            throw CompanionDeviceOfflineException::make();
        }

        if (! $device->hasLinkedProject($task->project)) {
            throw ProjectNotLinkedToDeviceException::make();
        }

        $cli = $agent->toCompanionAgentCli();

        if (! $device->hasDetectedAgent($cli)) {
            throw CompanionAgentMissingException::forAgent($agent);
        }

        if ($device->isAgentSignedOut($cli)) {
            throw CompanionAgentSignedOutException::forAgent($agent);
        }

        return DB::transaction(function () use ($user, $task, $device, $agent, $runBrief): AgentRun {
            $lockedDevice = CompanionDevice::query()
                ->whereKey($device->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedDevice->isRevoked()) {
                throw CompanionDeviceRevokedException::make();
            }

            if (AgentRun::query()->where('companion_device_id', $lockedDevice->id)->active()->exists()) {
                throw DeviceAlreadyHasActiveRunException::make();
            }

            $run = AgentRun::query()->create([
                'user_id' => $user->id,
                'companion_device_id' => $lockedDevice->id,
                'project_id' => $task->project_id,
                'task_id' => $task->id,
                'agent' => $agent,
                'status' => AgentRunStatus::Pending,
            ]);

            $run->update([
                'branch_name' => AgentRun::BRANCH_PREFIX.$run->id,
            ]);

            if ($runBrief instanceof RunBrief) {
                $run = ($this->snapshotRunBrief)($run, $runBrief);
            }

            CompanionJob::query()->create([
                'companion_device_id' => $lockedDevice->id,
                'user_id' => $user->id,
                'type' => CompanionJobType::AgentRun,
                'payload' => [
                    'agent_run_id' => $run->id,
                ],
                'status' => CompanionJobStatus::Pending,
                'expires_at' => now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS),
            ]);

            if ($task->status !== TaskStatus::Doing) {
                $task->changeStatus(TaskStatus::Doing);
            }

            return $run->refresh();
        });
    }
}
