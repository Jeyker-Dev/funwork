<?php

namespace App\Actions\Companion;

use App\Enums\CompanionJobStatus;
use App\Models\CompanionJob;

class ExpireCompanionJobsAction
{
    public function __invoke(): int
    {
        return CompanionJob::query()
            ->expiredPending()
            ->update([
                'status' => CompanionJobStatus::Expired,
            ]);
    }
}
