<?php

namespace App\Actions\Companion;

use App\Enums\AcpPlanEntryStatus;
use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\TaskStep;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ApplyAgentRunPlanAction
{
    /**
     * Map ACP plan payloads onto the run task's steps and store unmatched entries as extras on the run.
     *
     * @param  list<array<string, mixed>>  $planPayloads
     */
    public function __invoke(AgentRun $run, array $planPayloads): void
    {
        if ($planPayloads === []) {
            return;
        }

        DB::transaction(function () use ($run, $planPayloads): void {
            /** @var Collection<int, TaskStep> $steps */
            $steps = TaskStep::query()
                ->where('task_id', $run->task_id)
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $stepsByNormalizedTitle = $steps->groupBy(
                fn (TaskStep $step): string => $this->normalizeTitle($step->title)
            );

            $planExtras = [];

            foreach ($planPayloads as $planPayload) {
                $planExtras = $this->applyPlanEntries(
                    $run,
                    $planPayload['entries'] ?? [],
                    $stepsByNormalizedTitle,
                );
            }

            $run->update([
                'plan_extras' => $planExtras,
                'plan_warning' => null,
            ]);
        });
    }

    /**
     * @param  Collection<string, Collection<int, TaskStep>>  $stepsByNormalizedTitle
     * @return list<array{content: string, priority: ?string, status: string}>
     */
    private function applyPlanEntries(
        AgentRun $run,
        mixed $rawEntries,
        Collection $stepsByNormalizedTitle,
    ): array {
        if (! is_array($rawEntries)) {
            return [];
        }

        $extras = [];

        foreach ($rawEntries as $planEntry) {
            if (! is_array($planEntry)) {
                continue;
            }

            $rawContent = $planEntry['content'] ?? null;
            $rawStatus = $planEntry['status'] ?? null;

            if (! is_string($rawContent) || ! is_string($rawStatus)) {
                continue;
            }

            $trimmedContent = trim($rawContent);
            $acpStatus = AcpPlanEntryStatus::tryFrom(trim($rawStatus));

            if ($trimmedContent === '' || $acpStatus === null) {
                continue;
            }

            /** @var Collection<int, TaskStep>|null $matchedSteps */
            $matchedSteps = $stepsByNormalizedTitle->get($this->normalizeTitle($trimmedContent));

            if ($matchedSteps === null || $matchedSteps->isEmpty()) {
                $rawPriority = $planEntry['priority'] ?? null;
                $trimmedPriority = is_string($rawPriority) ? trim($rawPriority) : '';

                $extras[] = [
                    'content' => $trimmedContent,
                    'priority' => $trimmedPriority !== '' ? $trimmedPriority : null,
                    'status' => $acpStatus->value,
                ];

                continue;
            }

            $nextStatus = $acpStatus->toTaskStepStatus();

            foreach ($matchedSteps as $step) {
                $becomesDone = $nextStatus === TaskStepStatus::Done
                    && ($step->status !== TaskStepStatus::Done || $step->completed_by_run_id === null);

                $step->status = $nextStatus;

                if ($becomesDone) {
                    $step->completed_by_run_id = $run->id;
                }

                $step->save();
            }
        }

        return $extras;
    }

    private function normalizeTitle(string $title): string
    {
        return mb_strtolower(trim($title));
    }
}
