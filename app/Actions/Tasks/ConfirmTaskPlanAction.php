<?php

namespace App\Actions\Tasks;

use App\Enums\PlanRiskCategory;
use App\Exceptions\Tasks\EmptyTaskPlanException;
use App\Exceptions\Tasks\PlanRiskNotAcknowledgedException;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ConfirmTaskPlanAction
{
    public function __invoke(
        Task $task,
        User $user,
        PlanRiskCategory $category = PlanRiskCategory::None,
        bool $acknowledged = false,
    ): Task {
        Gate::forUser($user)->authorize('update', $task);

        if (! $task->steps()->exists()) {
            throw EmptyTaskPlanException::make();
        }

        if ($category->requiresAcknowledgement() && ! $acknowledged) {
            throw PlanRiskNotAcknowledgedException::forCategory($category);
        }

        $task->confirmPlan($category, $acknowledged);

        return $task->refresh();
    }
}
