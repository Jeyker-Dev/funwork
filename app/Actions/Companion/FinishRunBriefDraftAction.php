<?php

namespace App\Actions\Companion;

use App\Actions\RunBriefs\CompleteRunBriefDraftAction;
use App\Actions\RunBriefs\Support\RunBriefPromptBuilder;
use App\Data\Companion\FinishRunBriefDraftData;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\Companion\RunBriefDraftNotFoundException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\RunBrief;
use Illuminate\Support\Facades\DB;

class FinishRunBriefDraftAction
{
    public function __construct(
        private readonly CompleteRunBriefDraftAction $completeDraft,
        private readonly RunBriefPromptBuilder $promptBuilder,
    ) {}

    public function __invoke(CompanionDevice $device, int $runBriefId, FinishRunBriefDraftData $input): RunBrief
    {
        return DB::transaction(function () use ($device, $runBriefId, $input): RunBrief {
            $runBrief = RunBrief::query()
                ->whereKey($runBriefId)
                ->lockForUpdate()
                ->first();

            if (! $runBrief instanceof RunBrief || ! $this->isJobOwnedBy($device, $runBrief)) {
                throw RunBriefDraftNotFoundException::make();
            }

            if (! $runBrief->isPendingGeneration()) {
                return $runBrief;
            }

            $failureReason = $this->recordOutcome($runBrief, $input);

            $this->finalizeJob($device, $runBrief, $failureReason);

            return $runBrief->refresh();
        });
    }

    private function isJobOwnedBy(CompanionDevice $device, RunBrief $runBrief): bool
    {
        return CompanionJob::query()
            ->where('companion_device_id', $device->id)
            ->where('type', CompanionJobType::RunBriefDraft->value)
            ->where('payload->run_brief_id', $runBrief->id)
            ->exists();
    }

    private function recordOutcome(RunBrief $runBrief, FinishRunBriefDraftData $input): ?string
    {
        if ($input->status === CompanionJobStatus::Failed) {
            $failureReason = $input->failureReason ?? RunBrief::GENERATION_FAILURE_MESSAGE;
            $runBrief->markFailedIfDraft($failureReason);

            return $failureReason;
        }

        try {
            $parsed = $this->promptBuilder->parseResponse($input->content ?? '');

            ($this->completeDraft)($runBrief, $parsed['content'], $parsed['sources'] !== [] ? $parsed['sources'] : ($input->sources ?? []));

            return null;
        } catch (BusinessRuleException $exception) {
            $runBrief->markFailedIfDraft($exception->getMessage());

            return $exception->getMessage();
        }
    }

    private function finalizeJob(CompanionDevice $device, RunBrief $runBrief, ?string $failureReason): void
    {
        $jobStatus = $failureReason === null ? CompanionJobStatus::Completed : CompanionJobStatus::Failed;

        $result = $failureReason === null
            ? ['run_brief_id' => $runBrief->id]
            : ['run_brief_id' => $runBrief->id, 'reason' => $failureReason];

        CompanionJob::query()
            ->where('companion_device_id', $device->id)
            ->where('type', CompanionJobType::RunBriefDraft->value)
            ->whereIn('status', [CompanionJobStatus::Pending, CompanionJobStatus::Claimed])
            ->where('payload->run_brief_id', $runBrief->id)
            ->update([
                'status' => $jobStatus,
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'completed_at' => now(),
            ]);
    }
}
