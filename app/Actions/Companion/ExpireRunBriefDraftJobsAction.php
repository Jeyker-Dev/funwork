<?php

namespace App\Actions\Companion;

use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\CompanionJob;
use App\Models\RunBrief;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class ExpireRunBriefDraftJobsAction
{
    public const int CLAIMED_TIMEOUT_MINUTES = 10;

    public function __invoke(CarbonInterface $now, CarbonInterface $claimedCutoff): int
    {
        $jobs = CompanionJob::query()
            ->where('type', CompanionJobType::RunBriefDraft->value)
            ->where(static function (Builder $query) use ($now, $claimedCutoff): void {
                $query->where(static function (Builder $pending) use ($now): void {
                    $pending->where('status', CompanionJobStatus::Pending->value)
                        ->where('expires_at', '<=', $now);
                })->orWhere(static function (Builder $claimed) use ($claimedCutoff): void {
                    $claimed->where('status', CompanionJobStatus::Claimed->value)
                        ->where('claimed_at', '<=', $claimedCutoff);
                });
            })
            ->get();

        foreach ($jobs as $job) {
            $runBriefId = $job->payload['run_brief_id'] ?? null;

            RunBrief::query()
                ->whereKey($runBriefId)
                ->first()
                ?->markFailedIfDraft(RunBrief::GENERATION_FAILURE_MESSAGE);

            $reason = $job->isClaimed()
                ? 'The companion device did not finish the run brief in time.'
                : 'The companion device did not claim the run brief in time.';

            CompanionJob::query()
                ->whereKey($job->id)
                ->whereIn('status', [CompanionJobStatus::Pending->value, CompanionJobStatus::Claimed->value])
                ->update([
                    'status' => CompanionJobStatus::Failed->value,
                    'result' => json_encode(['run_brief_id' => $runBriefId, 'reason' => $reason], JSON_THROW_ON_ERROR),
                    'completed_at' => $now,
                ]);
        }

        return $jobs->count();
    }
}
