<?php

namespace App\Actions\AiConversations;

use App\Models\AiMessage;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DismissAskPlanChangeAction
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

        return DB::transaction(function () use ($message, $stepId): AiMessage {
            $lockedMessage = AiMessage::query()->lockForUpdate()->findOrFail($message->id);
            $pending = $lockedMessage->pendingPlanConfirmations();

            $remainingPending = array_values(array_filter(
                $pending,
                static fn (array $entry): bool => (int) ($entry['step_id'] ?? 0) !== $stepId,
            ));

            if (count($remainingPending) === count($pending)) {
                return $lockedMessage;
            }

            $applied = $lockedMessage->appliedPlanChanges();
            $undoneAt = is_array($lockedMessage->plan_changes) ? ($lockedMessage->plan_changes['undone_at'] ?? null) : null;

            $planChanges = ($applied !== [] || $remainingPending !== [])
                ? [
                    'applied' => $applied,
                    'pending_confirmation' => $remainingPending,
                    'undone_at' => $undoneAt,
                ]
                : null;

            $lockedMessage->update([
                'plan_changes' => $planChanges,
            ]);

            return $lockedMessage->refresh();
        });
    }
}
