<?php

namespace App\Actions\Companion;

use App\Exceptions\Companion\CompanionJobNotCompletableException;
use App\Exceptions\Companion\CompanionJobNotFoundException;
use App\Exceptions\Companion\CompanionJobResultTooLargeException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use Illuminate\Support\Facades\DB;

class CompleteCompanionJobAction
{
    /**
     * @param  array<string, mixed>  $result
     */
    public function __invoke(CompanionDevice $device, CompanionJob $job, array $result): CompanionJob
    {
        if ($job->companion_device_id !== $device->id) {
            throw CompanionJobNotFoundException::make();
        }

        $encoded = json_encode($result, JSON_THROW_ON_ERROR);

        if (strlen($encoded) > CompanionJob::MAX_RESULT_BYTES) {
            throw CompanionJobResultTooLargeException::make();
        }

        return DB::transaction(function () use ($device, $job, $result): CompanionJob {
            $lockedJob = CompanionJob::query()
                ->whereKey($job->id)
                ->where('companion_device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if ($lockedJob === null) {
                throw CompanionJobNotFoundException::make();
            }

            if (! $lockedJob->isClaimed()) {
                throw CompanionJobNotCompletableException::make();
            }

            $lockedJob->markCompleted($result);

            return $lockedJob->refresh();
        });
    }
}
