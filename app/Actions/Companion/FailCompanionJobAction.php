<?php

namespace App\Actions\Companion;

use App\Exceptions\Companion\CompanionJobNotCompletableException;
use App\Exceptions\Companion\CompanionJobNotFoundException;
use App\Exceptions\Companion\CompanionJobResultTooLargeException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use Illuminate\Support\Facades\DB;

class FailCompanionJobAction
{
    public function __invoke(
        CompanionDevice $device,
        CompanionJob $job,
        string $reason,
        ?string $errorCode = null,
    ): CompanionJob {
        if ($job->companion_device_id !== $device->id) {
            throw CompanionJobNotFoundException::make();
        }

        $failurePayload = array_filter([
            'reason' => trim($reason),
            'error_code' => $errorCode !== null ? trim($errorCode) : null,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        $encoded = json_encode($failurePayload, JSON_THROW_ON_ERROR);

        if (strlen($encoded) > CompanionJob::MAX_RESULT_BYTES) {
            throw CompanionJobResultTooLargeException::make();
        }

        return DB::transaction(function () use ($device, $job, $failurePayload): CompanionJob {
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

            $lockedJob->markFailed($failurePayload);

            return $lockedJob->refresh();
        });
    }
}
