<?php

namespace App\Actions\Tasks;

use App\Enums\PlanRiskCategory;
use App\Exceptions\Tasks\EmptyTaskPlanException;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class AcknowledgeTaskPlanRiskAction
{
    public function __invoke(Task $task, User $user, PlanRiskCategory $category): Task
    {
        Gate::forUser($user)->authorize('update', $task);

        if (! $task->steps()->exists()) {
            throw EmptyTaskPlanException::make();
        }

        if (! $category->requiresAcknowledgement()) {
            return $task;
        }

        $task->acknowledgePlanRisk($category);

        return $task->refresh();
    }
}
