<?php

namespace App\Actions\Companion;

use App\Enums\AgentRunStatus;
use App\Enums\TaskStatus;
use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\Task;
use App\Models\TaskStep;

class SyncTaskStatusForFinishedRunAction
{
    public function __invoke(AgentRun $run): void
    {
        $task = Task::query()->with('steps')->find($run->task_id);

        if (! $task instanceof Task) {
            return;
        }

        if ($run->status === AgentRunStatus::Completed) {
            if ($this->allStepsCompletedWithoutWarning($run, $task) && $task->status !== TaskStatus::Done) {
                $task->changeStatus(TaskStatus::Done);
            }

            return;
        }

        if (
            in_array($run->status, [AgentRunStatus::Failed, AgentRunStatus::Cancelled], true)
            && $task->status !== TaskStatus::Planning
        ) {
            $task->changeStatus(TaskStatus::Planning);
        }
    }

    private function allStepsCompletedWithoutWarning(AgentRun $run, Task $task): bool
    {
        if ($run->plan_warning !== null || $task->steps->isEmpty()) {
            return false;
        }

        return $task->steps->every(
            static fn (TaskStep $step): bool => $step->status === TaskStepStatus::Done
        );
    }
}
