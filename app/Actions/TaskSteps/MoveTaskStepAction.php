<?php

namespace App\Actions\TaskSteps;

use App\Enums\TaskStepMoveDirection;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MoveTaskStepAction
{
    public function __invoke(User $user, TaskStep $step, TaskStepMoveDirection $direction): void
    {
        Gate::forUser($user)->authorize('update', $step);

        DB::transaction(function () use ($step, $direction): void {
            $orderedSteps = TaskStep::query()
                ->where('task_id', $step->task_id)
                ->orderBy('position')
                ->orderBy('id')
                ->get()
                ->values();

            $currentIndex = $orderedSteps->search(
                static fn (TaskStep $candidate): bool => $candidate->id === $step->id
            );

            if ($currentIndex === false) {
                return;
            }

            $targetIndex = match ($direction) {
                TaskStepMoveDirection::Up => $currentIndex - 1,
                TaskStepMoveDirection::Down => $currentIndex + 1,
            };

            if ($targetIndex < 0 || $targetIndex >= $orderedSteps->count()) {
                return;
            }

            $currentStep = $orderedSteps->get($currentIndex);
            $neighbor = $orderedSteps->get($targetIndex);

            if (! $currentStep instanceof TaskStep || ! $neighbor instanceof TaskStep) {
                return;
            }

            if ($currentStep->position === $neighbor->position) {
                foreach ($orderedSteps as $index => $orderedStep) {
                    $orderedStep->update(['position' => $index]);
                }
            }

            $currentPosition = $currentStep->position;
            $neighborPosition = $neighbor->position;

            $currentStep->update(['position' => $neighborPosition]);
            $neighbor->update(['position' => $currentPosition]);
        });
    }
}
