<?php

namespace App\Actions\Companion;

use App\Data\Companion\ReportAgentRunPermissionData;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Exceptions\Companion\DuplicateAgentPermissionRequestException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class ReportAgentRunPermissionAction
{
    public function __invoke(CompanionDevice $device, int $runId, ReportAgentRunPermissionData $input): AgentRunPermission
    {
        return DB::transaction(function () use ($device, $runId, $input): AgentRunPermission {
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

            $alreadyExists = AgentRunPermission::query()
                ->where('agent_run_id', $run->id)
                ->where('acp_request_id', $input->acpRequestId)
                ->exists();

            if ($alreadyExists) {
                throw DuplicateAgentPermissionRequestException::make();
            }

            $now = now();

            $permission = AgentRunPermission::query()->create([
                'agent_run_id' => $run->id,
                'acp_request_id' => $input->acpRequestId,
                'title' => $input->title,
                'kind' => $input->kind,
                'options' => $input->options,
                'status' => AgentPermissionStatus::Pending,
                'expires_at' => $now->addSeconds(AgentRunPermission::DECISION_TIMEOUT_SECONDS),
            ]);

            $run->update([
                'status' => AgentRunStatus::AwaitingApproval,
                'started_at' => $run->started_at ?? $now,
                'waiting_since' => null,
            ]);

            return $permission;
        });
    }
}
