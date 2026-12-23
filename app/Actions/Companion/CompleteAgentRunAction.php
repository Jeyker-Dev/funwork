<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\AgentRunNotWaitingForUserException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CompleteAgentRunAction
{
    public function __construct(
        private readonly SyncAgentRunPlanFromOutputAction $syncPlanFromOutput,
        private readonly SyncTaskStatusForFinishedRunAction $syncTaskStatusForFinishedRun,
    ) {}

    public function __invoke(User $user, AgentRun $run): AgentRun
    {
        Gate::forUser($user)->authorize('finish', $run);

        return DB::transaction(function () use ($run): AgentRun {
            $lockedRun = AgentRun::query()
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedRun->isActive()) {
                throw AgentRunAlreadyFinishedException::make();
            }

            if ($lockedRun->status !== AgentRunStatus::WaitingForUser) {
                throw AgentRunNotWaitingForUserException::make();
            }

            $now = now();

            AgentRunPermission::query()
                ->where('agent_run_id', $lockedRun->id)
                ->where('status', AgentPermissionStatus::Pending)
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $lockedRun->update([
                'status' => AgentRunStatus::Completed,
                'stop_reason' => AgentRun::USER_FINISHED_STOP_REASON,
                'started_at' => $lockedRun->started_at ?? $now,
                'waiting_since' => null,
                'finished_at' => $now,
                'cancel_requested_at' => $lockedRun->cancel_requested_at ?? $now,
            ]);

            ($this->syncPlanFromOutput)($lockedRun);

            $lockedRun = $lockedRun->refresh();
            ($this->syncTaskStatusForFinishedRun)($lockedRun);

            return $lockedRun;
        });
    }
}
