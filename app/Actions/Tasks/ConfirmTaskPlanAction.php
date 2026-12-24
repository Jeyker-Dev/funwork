<?php

namespace App\Actions\Tasks;

use App\Exceptions\Tasks\EmptyTaskPlanException;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ConfirmTaskPlanAction
{
    public function __invoke(Task $task, User $user): Task
    {
        Gate::forUser($user)->authorize('update', $task);

        if (! $task->steps()->exists()) {
            throw EmptyTaskPlanException::make();
        }

        $task->confirmPlan();

        return $task->refresh();
    }
}
