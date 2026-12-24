<?php

namespace App\Actions\AiConversations;

use App\Enums\TaskStepStatus;
use App\Models\AiMessage;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UndoAskPlanChangesAction
{
    public function __invoke(AiMessage $message, User $user): AiMessage
    {
        $conversation = $message->conversation()->with('task')->firstOrFail();
        Gate::forUser($user)->authorize('view', $conversation);

        $task = $conversation->task;

        if (! $task instanceof Task || $task->project_id !== $conversation->project_id) {
            return $message;
        }

        Gate::forUser($user)->authorize('update', $task);

        return DB::transaction(function () use ($message, $task): AiMessage {
            $lockedMessage = AiMessage::query()->lockForUpdate()->findOrFail($message->id);

            if ($lockedMessage->isPlanChangeUndone()) {
                return $lockedMessage;
            }

            $applied = $lockedMessage->appliedPlanChanges();

            if ($applied === []) {
                return $lockedMessage;
            }

            if ($applied !== []) {
                $task->invalidatePlanConfirmation();
            }

            foreach (array_reverse($applied) as $change) {
                $stepId = (int) ($change['step_id'] ?? 0);

                if ($stepId <= 0) {
                    continue;
                }

                if (($change['action'] ?? null) === ApplyAskPlanBlockAction::ACTION_CREATED) {
                    TaskStep::query()
                        ->where('task_id', $task->id)
                        ->whereKey($stepId)
                        ->delete();

                    continue;
                }

                $previousStatusValue = $change['previous_status'] ?? null;
                $previousStatus = is_string($previousStatusValue) ? TaskStepStatus::tryFrom($previousStatusValue) : null;

                if (! $previousStatus instanceof TaskStepStatus) {
                    continue;
                }

                $step = TaskStep::query()
                    ->where('task_id', $task->id)
                    ->whereKey($stepId)
                    ->lockForUpdate()
                    ->first();

                if (! $step instanceof TaskStep) {
                    continue;
                }

                $step->status = $previousStatus;
                $step->completed_by_run_id = isset($change['previous_completed_by_run_id'])
                    ? (int) $change['previous_completed_by_run_id']
                    : null;
                $step->save();
            }

            $planChanges = is_array($lockedMessage->plan_changes) ? $lockedMessage->plan_changes : [];
            $planChanges['undone_at'] = now()->toIso8601String();

            $lockedMessage->update([
                'plan_changes' => $planChanges,
            ]);

            return $lockedMessage->refresh();
        });
    }
}
