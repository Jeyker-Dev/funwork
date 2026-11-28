<?php

namespace App\Actions\Companion;

use App\Enums\CompanionJobStatus;
use App\Exceptions\Companion\CompanionJobNotClaimableException;
use App\Exceptions\Companion\CompanionJobNotFoundException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use Illuminate\Support\Facades\DB;

class ClaimCompanionJobAction
{
    public function __invoke(CompanionDevice $device, int $jobId): CompanionJob
    {
        $claimed = false;

        $job = DB::transaction(function () use ($device, $jobId, &$claimed): ?CompanionJob {
            $job = CompanionJob::query()
                ->whereKey($jobId)
                ->where('companion_device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if ($job === null) {
                return null;
            }

            if ($job->isPending() && $job->isExpired()) {
                $job->markExpired();

                return $job;
            }

            if (! $job->isPending()) {
                return $job;
            }

            $updated = CompanionJob::query()
                ->whereKey($job->id)
                ->where('companion_device_id', $device->id)
                ->where('status', CompanionJobStatus::Pending)
                ->where('expires_at', '>', now())
                ->update([
                    'status' => CompanionJobStatus::Claimed,
                    'claimed_at' => now(),
                ]);

            if ($updated !== 1) {
                return $job->refresh();
            }

            $claimed = true;

            return $job->refresh();
        });

        if ($job === null) {
            throw CompanionJobNotFoundException::make();
        }

        if (! $claimed) {
            if ($job->status === CompanionJobStatus::Expired) {
                throw CompanionJobNotClaimableException::expired();
            }

            throw CompanionJobNotClaimableException::alreadyHandled();
        }

        return $job;
    }
}
