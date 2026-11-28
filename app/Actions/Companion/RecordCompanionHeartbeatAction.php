<?php

namespace App\Actions\Companion;

use App\Data\Companion\CompanionHeartbeatData;
use App\Data\Companion\CompanionHeartbeatResultData;
use App\Enums\CompanionJobStatus;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;

class RecordCompanionHeartbeatAction
{
    public const string RATE_LIMITER_NAME = 'companion-heartbeat';

    public const int MAX_ATTEMPTS_PER_MINUTE = 12;

    private const int MAX_PENDING_JOBS_RETURNED = 20;

    public function __invoke(CompanionDevice $device, CompanionHeartbeatData $heartbeat): CompanionHeartbeatResultData
    {
        $device->recordHeartbeat($heartbeat->companionVersion, $heartbeat->agents);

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
}
