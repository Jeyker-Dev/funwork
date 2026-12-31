<?php

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Livewire\Features\SupportEvents\SupportEvents;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function liveStatusEventName(Project $project): string
{
    return 'echo-private:project.'.$project->id.',.task.status.changed';
}

function boardColumnIds(Testable $component, TaskStatus $status): array
{
    return $component->viewData('tasksByStatus')[$status->value]->pluck('id')->all();
}

function boardWithTodoTask(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Todo,
        'position' => 1,
    ]);

    return [$user, $project, $task];
}

it('subscribes to the private project channel using the custom event name', function () {
    [$user, $project] = boardWithTodoTask();

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.task-board', ['project' => $project]);

    $listeners = SupportEvents::getListenerEventNames($component->instance());

    expect($listeners)->toContain(liveStatusEventName($project));
});

it('moves the task to its new column when a status change arrives', function () {
    [$user, $project, $task] = boardWithTodoTask();

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.task-board', ['project' => $project]);

    expect(boardColumnIds($component, TaskStatus::Todo))->toBe([$task->id]);

    $task->changeStatus(TaskStatus::Doing);

    $component->dispatch(liveStatusEventName($project), [
        'taskId' => $task->id,
        'projectId' => $project->id,
        'status' => TaskStatus::Doing->value,
    ]);

    expect(boardColumnIds($component, TaskStatus::Doing))->toBe([$task->id])
        ->and(boardColumnIds($component, TaskStatus::Todo))->toBe([]);
});

it('refreshes the list view as well', function () {
    [$user, $project, $task] = boardWithTodoTask();

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.task-board', ['project' => $project])
        ->set('view', 'list');

    $task->changeStatus(TaskStatus::Done);

    $component->dispatch(liveStatusEventName($project), [
        'taskId' => $task->id,
        'projectId' => $project->id,
        'status' => TaskStatus::Done->value,
    ]);

    expect(boardColumnIds($component, TaskStatus::Done))->toBe([$task->id]);
});

it('ignores an event for a task id the project does not know', function () {
    [$user, $project, $task] = boardWithTodoTask();

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.task-board', ['project' => $project]);

    Task::withoutEvents(fn () => $task->update(['status' => TaskStatus::Doing]));

    $component->dispatch(liveStatusEventName($project), [
        'taskId' => 999_999,
        'projectId' => $project->id,
        'status' => TaskStatus::Doing->value,
    ]);

    expect(boardColumnIds($component, TaskStatus::Todo))->toBe([$task->id]);
});

it('ignores an event for a task that belongs to another project', function () {
    [$user, $project, $task] = boardWithTodoTask();
    $foreignTask = Task::factory()->create([
        'project_id' => Project::factory()->create()->id,
        'status' => TaskStatus::Todo,
    ]);

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.task-board', ['project' => $project]);

    Task::withoutEvents(fn () => $task->update(['status' => TaskStatus::Doing]));

    $component->dispatch(liveStatusEventName($project), [
        'taskId' => $foreignTask->id,
        'projectId' => $project->id,
        'status' => TaskStatus::Doing->value,
    ]);

    expect(boardColumnIds($component, TaskStatus::Todo))->toBe([$task->id]);
});
