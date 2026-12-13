<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class ExpireAgentRunStateAction
{
    /**
     * @return array{expired_permissions: int, failed_runs: int, timed_out_waiting_runs: int}
     */
    public function __invoke(): array
    {
        $now = now();
        $onlineCutoff = $now->copy()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS);
        $waitingCutoff = $now->copy()->subMinutes((int) config('companion.waiting_timeout_minutes'));

        return DB::transaction(function () use ($now, $onlineCutoff, $waitingCutoff): array {
            $expiredPermissions = AgentRunPermission::query()
                ->expiredPending()
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $staleRunIds = AgentRun::query()
                ->active()
                ->whereHas('companionDevice', static function ($query) use ($onlineCutoff): void {
                    $query->whereNotNull('revoked_at')
                        ->orWhere(static function ($offlineQuery) use ($onlineCutoff): void {
                            $offlineQuery->whereNull('last_seen_at')
                                ->orWhere('last_seen_at', '<', $onlineCutoff);
                        });
                })
                ->pluck('id');

            $failedRuns = 0;

            if ($staleRunIds->isNotEmpty()) {
                $failedRuns = AgentRun::query()
                    ->whereIn('id', $staleRunIds)
                    ->whereIn('status', AgentRunStatus::activeValues())
                    ->update([
                        'status' => AgentRunStatus::Failed,
                        'failure_reason' => AgentRun::OFFLINE_FAILURE_REASON,
                        'waiting_since' => null,
                        'finished_at' => $now,
                    ]);

                AgentRunPermission::query()
                    ->whereIn('agent_run_id', $staleRunIds)
                    ->where('status', AgentPermissionStatus::Pending)
                    ->update([
                        'status' => AgentPermissionStatus::Expired,
                    ]);
            }

            $timedOutWaitingRuns = AgentRun::query()
                ->where('status', AgentRunStatus::WaitingForUser)
                ->whereNotNull('waiting_since')
                ->where('waiting_since', '<', $waitingCutoff)
                ->update([
                    'status' => AgentRunStatus::Cancelled,
                    'stop_reason' => AgentRun::WAITING_TIMEOUT_STOP_REASON,
                    'waiting_since' => null,
                    'finished_at' => $now,
                ]);

            return [
                'expired_permissions' => $expiredPermissions,
                'failed_runs' => $failedRuns,
                'timed_out_waiting_runs' => $timedOutWaitingRuns,
            ];
        });
    }
}
