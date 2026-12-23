<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ExpireAgentRunStateAction
{
    public function __construct(
        private readonly SyncTaskStatusForFinishedRunAction $syncTaskStatusForFinishedRun,
    ) {}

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
                ->lockForUpdate()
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

                if ($failedRuns > 0) {
                    $this->failJobsForRuns($staleRunIds, AgentRun::OFFLINE_FAILURE_REASON, $now);

                    $expiredRuns = AgentRun::query()
                        ->whereIn('id', $staleRunIds)
                        ->where('status', AgentRunStatus::Failed)
                        ->get();

                    foreach ($expiredRuns as $expiredRun) {
                        ($this->syncTaskStatusForFinishedRun)($expiredRun);
                    }
                }
            }

            $timedOutWaitingRunIds = AgentRun::query()
                ->where('status', AgentRunStatus::WaitingForUser)
                ->whereNotNull('waiting_since')
                ->where('waiting_since', '<', $waitingCutoff)
                ->lockForUpdate()
                ->pluck('id');

            $timedOutWaitingRuns = 0;

            if ($timedOutWaitingRunIds->isNotEmpty()) {
                $timedOutWaitingRuns = AgentRun::query()
                    ->whereIn('id', $timedOutWaitingRunIds)
                    ->where('status', AgentRunStatus::WaitingForUser)
                    ->update([
                        'status' => AgentRunStatus::ClosedForInactivity,
                        'stop_reason' => AgentRun::WAITING_TIMEOUT_STOP_REASON,
                        'waiting_since' => null,
                        'finished_at' => $now,
                    ]);

                if ($timedOutWaitingRuns > 0) {
                    $this->failJobsForRuns($timedOutWaitingRunIds, AgentRun::WAITING_TIMEOUT_FAILURE_REASON, $now);
                }
            }

            return [
                'expired_permissions' => $expiredPermissions,
                'failed_runs' => $failedRuns,
                'timed_out_waiting_runs' => $timedOutWaitingRuns,
            ];
        });
    }

    /**
     * @param  Collection<int, int>  $runIds
     */
    private function failJobsForRuns(Collection $runIds, string $reason, CarbonInterface $now): void
    {
        if ($runIds->isEmpty()) {
            return;
        }

        CompanionJob::query()
            ->where('type', CompanionJobType::AgentRun)
            ->whereIn('status', [CompanionJobStatus::Pending, CompanionJobStatus::Claimed])
            ->whereIn('payload->agent_run_id', $runIds->all())
            ->update([
                'status' => CompanionJobStatus::Failed,
                'result' => json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
                'completed_at' => $now,
            ]);
    }
}
