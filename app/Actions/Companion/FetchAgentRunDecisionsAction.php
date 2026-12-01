<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class FetchAgentRunDecisionsAction
{
    /**
     * @return array{cancel_requested: bool, decisions: list<array<string, mixed>>}
     */
    public function __invoke(CompanionDevice $device, int $runId): array
    {
        return DB::transaction(function () use ($device, $runId): array {
            $run = AgentRun::query()
                ->whereKey($runId)
                ->where('companion_device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                throw AgentRunNotFoundException::make();
            }

            AgentRunPermission::query()
                ->where('agent_run_id', $run->id)
                ->expiredPending()
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $decisions = AgentRunPermission::query()
                ->where('agent_run_id', $run->id)
                ->where('status', '!=', AgentPermissionStatus::Pending)
                ->whereNull('delivered_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($decisions->isNotEmpty()) {
                AgentRunPermission::query()
                    ->whereIn('id', $decisions->pluck('id'))
                    ->whereNull('delivered_at')
                    ->update([
                        'delivered_at' => now(),
                    ]);

                if ($run->status === AgentRunStatus::AwaitingApproval) {
                    $hasRemainingPending = AgentRunPermission::query()
                        ->where('agent_run_id', $run->id)
                        ->where('status', AgentPermissionStatus::Pending)
                        ->exists();

                    if (! $hasRemainingPending) {
                        $run->update([
                            'status' => AgentRunStatus::Running,
                        ]);
                    }
                }
            }

            return [
                'cancel_requested' => $run->isCancelRequested(),
                'decisions' => $decisions
                    ->map(static fn (AgentRunPermission $permission): array => $permission->toCompanionDecisionArray())
                    ->values()
                    ->all(),
            ];
        });
    }
}
