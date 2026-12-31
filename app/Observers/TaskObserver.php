<?php

namespace App\Observers;

use App\Events\TaskStatusChanged;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

class TaskObserver
{
    public function updated(Task $task): void
    {
        if (! $task->wasChanged('status')) {
            return;
        }

        $taskId = (int) $task->id;
        $projectId = (int) $task->project_id;
        $status = $task->status->value;

        DB::afterCommit(static function () use ($taskId, $projectId, $status): void {
            TaskStatusChanged::dispatch($taskId, $projectId, $status);
        });
    }
}
