<?php

namespace App\Actions\TaskSteps;

use App\Enums\TaskStepStatus;
use App\Exceptions\TaskSteps\EmptyTaskStepTitleException;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AddTaskStepAction
{
    public function __invoke(User $user, Task $task, string $title): TaskStep
    {
        Gate::forUser($user)->authorize('update', $task);

        $trimmedTitle = trim($title);

        if ($trimmedTitle === '') {
            throw EmptyTaskStepTitleException::make();
        }

        return DB::transaction(function () use ($task, $trimmedTitle): TaskStep {
            $maxPosition = $task->steps()->max('position');
            $nextPosition = $maxPosition === null ? 0 : (int) $maxPosition + 1;

            return TaskStep::create([
                'task_id' => $task->id,
                'title' => $trimmedTitle,
                'position' => $nextPosition,
                'status' => TaskStepStatus::Pending,
            ]);
        });
    }
}
