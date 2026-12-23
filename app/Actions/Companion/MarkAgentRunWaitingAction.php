<?php

namespace App\Actions\Companion;

use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Models\AgentRun;
use App\Models\CompanionDevice;
use App\Notifications\AgentRunWaitingForUserNotification;
use Illuminate\Support\Facades\DB;

class MarkAgentRunWaitingAction
{
    public function __construct(
        private readonly SyncAgentRunPlanFromOutputAction $syncPlanFromOutput,
    ) {}

    public function __invoke(CompanionDevice $device, int $runId): AgentRun
    {
        [$waitingRun, $transitionedToWaiting] = DB::transaction(function () use ($device, $runId): array {
            $run = AgentRun::query()
                ->whereKey($runId)
                ->where('companion_device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                throw AgentRunNotFoundException::make();
            }

            if (! $run->isActive()) {
                throw AgentRunAlreadyFinishedException::make();
            }

            $transitioned = $run->status !== AgentRunStatus::WaitingForUser;
            $now = now();

            $run->update([
                'status' => AgentRunStatus::WaitingForUser,
                'started_at' => $run->started_at ?? $now,
                'waiting_since' => $now,
            ]);

            ($this->syncPlanFromOutput)($run);

            return [$run->refresh(), $transitioned];
        });

        if ($transitionedToWaiting) {
            $waitingRun->loadMissing(['user', 'task:id,title']);
            $waitingRun->user?->notify(new AgentRunWaitingForUserNotification($waitingRun));
        }

        return $waitingRun;
    }
}
