<?php

namespace App\Actions\Companion;

use App\Data\Companion\CompanionHeartbeatData;
use App\Data\Companion\CompanionHeartbeatResultData;
use App\Enums\CompanionJobStatus;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;

class RecordCompanionHeartbeatAction
{
    public const string RATE_LIMITER_NAME = 'companion-heartbeat';

    public const int MAX_ATTEMPTS_PER_MINUTE = 12;

    private const int MAX_PENDING_JOBS_RETURNED = 20;

    public function __invoke(CompanionDevice $device, CompanionHeartbeatData $heartbeat): CompanionHeartbeatResultData
    {
        $accessibleLinkedProjectIds = $this->resolveAccessibleProjectIds($device, $heartbeat->linkedProjectIds);

        $device->recordHeartbeat($heartbeat->companionVersion, $heartbeat->agents, $accessibleLinkedProjectIds);

        CompanionJob::query()
            ->where('companion_device_id', $device->id)
            ->expiredPending()
            ->update([
                'status' => CompanionJobStatus::Expired,
            ]);

        $pendingJobs = CompanionJob::query()
            ->pendingUnexpiredForDevice($device)
            ->orderBy('id')
            ->limit(self::MAX_PENDING_JOBS_RETURNED)
            ->get();

        return new CompanionHeartbeatResultData(
            heartbeatInterval: CompanionDevice::HEARTBEAT_INTERVAL_SECONDS,
            pendingJobs: $pendingJobs,
        );
    }

    /**
     * @param  list<int>|null  $candidateProjectIds
     * @return list<int>|null
     */
    private function resolveAccessibleProjectIds(CompanionDevice $device, ?array $candidateProjectIds): ?array
    {
        if ($candidateProjectIds === null) {
            return null;
        }

        if ($candidateProjectIds === []) {
            return [];
        }

        $ownedIds = Project::query()
            ->where('owner_id', $device->user_id)
            ->whereIn('id', $candidateProjectIds)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_intersect($candidateProjectIds, $ownedIds));
    }
}
