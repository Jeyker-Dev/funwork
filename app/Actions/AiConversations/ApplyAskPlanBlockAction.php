<?php

namespace App\Actions\AiConversations;

use App\Actions\Companion\Support\AgentRunPlanBlock;
use App\Enums\AcpPlanEntryStatus;
use App\Exceptions\Companion\AgentRunPlanBlockInvalidException;
use App\Exceptions\Companion\AgentRunPlanBlockMissingException;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Task;
use App\Models\TaskStep;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ApplyAskPlanBlockAction
{
    public const string ACTION_UPDATED = 'updated';

    public const string ACTION_CREATED = 'created';

    public function __construct(
        private readonly AgentRunPlanBlock $planBlock,
    ) {}

    public function __invoke(AiMessage $message): void
    {
        $conversation = $message->conversation()->with(['task', 'user'])->first();

        if (! $conversation instanceof AiConversation) {
            return;
        }

        $task = $conversation->task;

        if (! $task instanceof Task || $task->project_id !== $conversation->project_id) {
            return;
        }

        if (! $conversation->user?->can('update', $task)) {
            return;
        }

        try {
            $entries = $this->planBlock->parse($message->content);
        } catch (AgentRunPlanBlockMissingException) {
            return;
        } catch (AgentRunPlanBlockInvalidException $exception) {
            $message->update([
                'plan_warning' => mb_substr($exception->getMessage(), 0, AiMessage::MAX_PLAN_WARNING_LENGTH),
                'plan_changes' => null,
            ]);

            return;
        }

        $deduplicatedEntries = $this->deduplicateByNormalizedTitle($entries);

        DB::transaction(function () use ($message, $task, $deduplicatedEntries): void {
            /** @var Collection<int, TaskStep> $steps */
            $steps = TaskStep::query()
                ->where('task_id', $task->id)
                ->orderBy('position')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $stepsByNormalizedTitle = $steps->groupBy(
                fn (TaskStep $step): string => $this->normalizeTitle($step->title)
            );

            $maxPosition = $steps->max('position');
            $nextPosition = $maxPosition === null ? 0 : (int) $maxPosition + 1;

            $applied = [];
            $pendingConfirmation = [];

            foreach ($deduplicatedEntries as $normalizedTitle => $entry) {
                $acpStatus = AcpPlanEntryStatus::from($entry['status']);
                $nextStatus = $acpStatus->toTaskStepStatus();

                /** @var Collection<int, TaskStep>|null $matchedSteps */
                $matchedSteps = $stepsByNormalizedTitle->get($normalizedTitle);

                if ($matchedSteps === null || $matchedSteps->isEmpty()) {
                    $createdStep = TaskStep::query()->create([
                        'task_id' => $task->id,
                        'title' => $entry['content'],
                        'position' => $nextPosition,
                        'status' => $nextStatus,
                        'completed_by_run_id' => null,
                    ]);
                    $nextPosition++;

                    $applied[] = [
                        'step_id' => $createdStep->id,
                        'action' => self::ACTION_CREATED,
                        'title' => $createdStep->title,
                        'previous_status' => null,
                        'previous_completed_by_run_id' => null,
                        'next_status' => $nextStatus->value,
                    ];

                    continue;
                }

                foreach ($matchedSteps as $step) {
                    if ($step->status === $nextStatus) {
                        continue;
                    }

                    if ($step->isCompletedByRun()) {
                        $pendingConfirmation[] = [
                            'step_id' => $step->id,
                            'title' => $step->title,
                            'current_status' => $step->status->value,
                            'completed_by_run_id' => (int) $step->completed_by_run_id,
                            'proposed_status' => $nextStatus->value,
                        ];

                        continue;
                    }

                    $previousStatus = $step->status;
                    $previousRunId = $step->completed_by_run_id;

                    $step->status = $nextStatus;
                    $step->save();

                    $applied[] = [
                        'step_id' => $step->id,
                        'action' => self::ACTION_UPDATED,
                        'title' => $step->title,
                        'previous_status' => $previousStatus->value,
                        'previous_completed_by_run_id' => $previousRunId,
                        'next_status' => $nextStatus->value,
                    ];
                }
            }

            $planChanges = ($applied !== [] || $pendingConfirmation !== [])
                ? [
                    'applied' => $applied,
                    'pending_confirmation' => $pendingConfirmation,
                    'undone_at' => null,
                ]
                : null;

            $message->update([
                'plan_warning' => null,
                'plan_changes' => $planChanges,
            ]);

            if ($applied !== []) {
                $task->invalidatePlanConfirmation();
            }
        });
    }

    /**
     * @param  list<array{content: string, priority: ?string, status: string}>  $entries
     * @return array<string, array{content: string, priority: ?string, status: string}>
     */
    private function deduplicateByNormalizedTitle(array $entries): array
    {
        $deduplicated = [];

        foreach ($entries as $entry) {
            $deduplicated[$this->normalizeTitle($entry['content'])] = $entry;
        }

        return $deduplicated;
    }

    private function normalizeTitle(string $title): string
    {
        return mb_strtolower(trim($title));
    }
}
