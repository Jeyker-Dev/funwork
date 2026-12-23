<?php

namespace App\Actions\Companion;

use App\Data\Companion\FinishAgentRunData;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class FinishAgentRunAction
{
    public function __construct(
        private readonly SyncAgentRunPlanFromOutputAction $syncPlanFromOutput,
        private readonly SyncTaskStatusForFinishedRunAction $syncTaskStatusForFinishedRun,
    ) {}

    public function __invoke(CompanionDevice $device, int $runId, FinishAgentRunData $input): AgentRun
    {
        return DB::transaction(function () use ($device, $runId, $input): AgentRun {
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

            $now = now();
            $truncatedDiff = $this->truncateDiff($input->diff);

            AgentRunPermission::query()
                ->where('agent_run_id', $run->id)
                ->where('status', AgentPermissionStatus::Pending)
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $run->update([
                'status' => $input->status,
                'stop_reason' => $input->stopReason,
                'usage' => $input->usage,
                'diff_stat' => $input->diffStat,
                'diff' => $truncatedDiff,
                'failure_reason' => $input->failureReason,
                'started_at' => $run->started_at ?? $now,
                'waiting_since' => null,
                'finished_at' => $now,
            ]);

            if ($input->status === AgentRunStatus::Completed) {
                ($this->syncPlanFromOutput)($run);
            }

            $run = $run->refresh();
            ($this->syncTaskStatusForFinishedRun)($run);

            return $run;
        });
    }

    private function truncateDiff(?string $diff): ?string
    {
        if ($diff === null) {
            return null;
        }

        if (strlen($diff) <= AgentRun::MAX_DIFF_BYTES) {
            return $diff;
        }

        return mb_strcut($diff, 0, AgentRun::MAX_DIFF_BYTES, 'UTF-8');
    }
}
