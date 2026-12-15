<?php

namespace App\Actions\Companion;

use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\CompanionJob;

class ExpireCompanionJobsAction
{
    public function __invoke(): int
    {
        return CompanionJob::query()
            ->expiredPending()
            ->where('type', '!=', CompanionJobType::RunBriefDraft->value)
            ->update([
                'status' => CompanionJobStatus::Expired,
            ]);
    }
}
