<?php

namespace App\Actions\AiConversations;

use App\Enums\TaskStepStatus;
use App\Models\AiMessage;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ConfirmAskPlanChangeAction
{
    public function __invoke(AiMessage $message, User $user, int $stepId): AiMessage
    {
        $conversation = $message->conversation()->with('task')->firstOrFail();
        Gate::forUser($user)->authorize('view', $conversation);

        $task = $conversation->task;

        if (! $task instanceof Task || $task->project_id !== $conversation->project_id) {
            return $message;
        }

        Gate::forUser($user)->authorize('update', $task);

        return DB::transaction(function () use ($message, $task, $stepId): AiMessage {
            $lockedMessage = AiMessage::query()->lockForUpdate()->findOrFail($message->id);
            $pending = $lockedMessage->pendingPlanConfirmations();

            $matchedIndex = null;
            $matchedEntry = null;

            foreach ($pending as $index => $entry) {
                if ((int) ($entry['step_id'] ?? 0) === $stepId) {
                    $matchedIndex = $index;
                    $matchedEntry = $entry;

                    break;
                }
            }

            if ($matchedIndex === null || $matchedEntry === null) {
                return $lockedMessage;
            }

            unset($pending[$matchedIndex]);
            $remainingPending = array_values($pending);

            $task->invalidatePlanConfirmation();

            $applied = $lockedMessage->isPlanChangeUndone() ? [] : $lockedMessage->appliedPlanChanges();
            $proposedStatus = TaskStepStatus::tryFrom((string) ($matchedEntry['proposed_status'] ?? ''));

            if ($proposedStatus instanceof TaskStepStatus) {
                $step = TaskStep::query()
                    ->where('task_id', $task->id)
                    ->whereKey($stepId)
                    ->lockForUpdate()
                    ->first();

                if ($step instanceof TaskStep) {
                    $previousStatus = $step->status;
                    $previousRunId = $step->completed_by_run_id;

                    $step->status = $proposedStatus;

                    if ($proposedStatus !== TaskStepStatus::Done) {
                        $step->completed_by_run_id = null;
                    }

                    $step->save();

                    $applied[] = [
                        'step_id' => $step->id,
                        'action' => ApplyAskPlanBlockAction::ACTION_UPDATED,
                        'title' => $step->title,
                        'previous_status' => $previousStatus->value,
                        'previous_completed_by_run_id' => $previousRunId,
                        'next_status' => $proposedStatus->value,
                    ];
                }
            }

            $planChanges = ($applied !== [] || $remainingPending !== [])
                ? [
                    'applied' => $applied,
                    'pending_confirmation' => $remainingPending,
                    'undone_at' => null,
                ]
                : null;

            $lockedMessage->update([
                'plan_changes' => $planChanges,
            ]);

            return $lockedMessage->refresh();
        });
    }
}
