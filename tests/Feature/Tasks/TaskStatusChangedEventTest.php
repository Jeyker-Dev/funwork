<?php

use App\Actions\Tasks\ReorderTasksAction;
use App\Enums\TaskStatus;
use App\Events\TaskStatusChanged;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function createTaskWithStatus(TaskStatus $status, ?Project $project = null): Task
{
    return Task::factory()->create([
        'project_id' => ($project ?? Project::factory()->create())->id,
        'status' => $status,
        'position' => 1,
    ]);
}

it('dispatches TaskStatusChanged when the status changes through changeStatus', function () {
    $task = createTaskWithStatus(TaskStatus::Todo);

    Event::fake([TaskStatusChanged::class]);

    $task->changeStatus(TaskStatus::Doing);

    Event::assertDispatched(TaskStatusChanged::class, fn (TaskStatusChanged $event) => $event->taskId === $task->id
        && $event->projectId === $task->project_id
        && $event->status === TaskStatus::Doing->value);
    Event::assertDispatchedTimes(TaskStatusChanged::class, 1);
});

it('does not dispatch TaskStatusChanged when the status is unchanged', function () {
    $task = createTaskWithStatus(TaskStatus::Doing);

    Event::fake([TaskStatusChanged::class]);

    $task->changeStatus(TaskStatus::Doing);

    Event::assertNotDispatched(TaskStatusChanged::class);
});

it('does not dispatch TaskStatusChanged when only other attributes change', function () {
    $task = createTaskWithStatus(TaskStatus::Doing);

    Event::fake([TaskStatusChanged::class]);

    $task->updateTitle('A different title');
    $task->update(['position' => 5]);

    Event::assertNotDispatched(TaskStatusChanged::class);
});

it('dispatches TaskStatusChanged only for tasks whose status changed in a kanban reorder', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $moved = createTaskWithStatus(TaskStatus::Todo, $project);
    $stays = Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Doing,
        'position' => 1,
    ]);

    $this->actingAs($user);
    Event::fake([TaskStatusChanged::class]);

    app(ReorderTasksAction::class)([
        TaskStatus::Doing->value => [$stays->id, $moved->id],
    ], $project->id);

    Event::assertDispatched(TaskStatusChanged::class, fn (TaskStatusChanged $event) => $event->taskId === $moved->id
        && $event->projectId === $project->id
        && $event->status === TaskStatus::Doing->value);
    Event::assertDispatchedTimes(TaskStatusChanged::class, 1);
});

it('dispatches nothing when the surrounding transaction rolls back', function () {
    $task = createTaskWithStatus(TaskStatus::Todo);

    Event::fake([TaskStatusChanged::class]);

    try {
        DB::transaction(function () use ($task) {
            $task->changeStatus(TaskStatus::Done);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(TaskStatusChanged::class);
});

it('dispatches after the surrounding transaction commits, not before', function () {
    $task = createTaskWithStatus(TaskStatus::Todo);

    Event::fake([TaskStatusChanged::class]);

    DB::transaction(function () use ($task) {
        $task->changeStatus(TaskStatus::Done);

        Event::assertNotDispatched(TaskStatusChanged::class);
    });

    Event::assertDispatched(TaskStatusChanged::class);
});

it('carries only the task id, project id and new status in the payload', function () {
    $task = Task::factory()->create([
        'project_id' => Project::factory()->create()->id,
        'title' => 'Secret launch plan',
        'description' => 'Confidential description',
        'status' => TaskStatus::Todo,
    ]);

    Event::fake([TaskStatusChanged::class]);

    $task->changeStatus(TaskStatus::Done);

    Event::assertDispatched(TaskStatusChanged::class, function (TaskStatusChanged $event) use ($task) {
        expect($event->broadcastWith())->toBe([
            'taskId' => $task->id,
            'projectId' => $task->project_id,
            'status' => TaskStatus::Done->value,
        ])->and(json_encode($event->broadcastWith()))
            ->not->toContain('Secret launch plan')
            ->not->toContain('Confidential description');

        return true;
    });
});
