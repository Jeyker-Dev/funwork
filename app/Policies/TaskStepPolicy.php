<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

class TaskStepPolicy
{
    public function view(User $user, TaskStep $taskStep): bool
    {
        return $taskStep->task instanceof Task
            && $user->can('view', $taskStep->task);
    }

    public function update(User $user, TaskStep $taskStep): bool
    {
        return $taskStep->task instanceof Task
            && $user->can('update', $taskStep->task);
    }

    public function delete(User $user, TaskStep $taskStep): bool
    {
        return $taskStep->task instanceof Task
            && $user->can('update', $taskStep->task);
    }
}
