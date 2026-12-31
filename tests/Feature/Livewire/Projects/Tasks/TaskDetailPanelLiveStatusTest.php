<?php

use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Livewire\Features\SupportEvents\SupportEvents;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function panelStatusEventName(Project $project): string
{
    return 'echo-private:project.'.$project->id.',.task.status.changed';
}

function openPanelForTodoTask(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Todo,
        'title' => 'Original title',
        'position' => 1,
    ]);

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id]);

    return [$component, $project, $task];
}

function sendPanelStatusEvent(Testable $component, Project $project, int $taskId, string $status): void
{
    $component->dispatch(panelStatusEventName($project), [
        'taskId' => $taskId,
        'projectId' => $project->id,
        'status' => $status,
    ]);
}

it('subscribes to the private project channel using the custom event name', function () {
    [$component, $project] = openPanelForTodoTask();

    expect(SupportEvents::getListenerEventNames($component->instance()))
        ->toContain(panelStatusEventName($project));
});

it('shows the new status when its own task changes elsewhere', function () {
    [$component, $project, $task] = openPanelForTodoTask();

    $task->changeStatus(TaskStatus::Done);
    sendPanelStatusEvent($component, $project, $task->id, TaskStatus::Done->value);

    $component->assertSet('form.status', TaskStatus::Done->value);
});

it('keeps unsaved edits to other fields when the status syncs', function () {
    [$component, $project, $task] = openPanelForTodoTask();

    $component->set('form.title', 'Unsaved new title');

    $task->changeStatus(TaskStatus::Doing);
    sendPanelStatusEvent($component, $project, $task->id, TaskStatus::Doing->value);

    $component->assertSet('form.status', TaskStatus::Doing->value)
        ->assertSet('form.title', 'Unsaved new title');
});

it('does not revert a remote status change when the panel is saved afterwards', function () {
    [$component, $project, $task] = openPanelForTodoTask();

    $task->changeStatus(TaskStatus::Done);
    sendPanelStatusEvent($component, $project, $task->id, TaskStatus::Done->value);

    $component->set('form.title', 'Renamed after remote change')->call('save');

    expect($task->fresh())
        ->status->toBe(TaskStatus::Done)
        ->title->toBe('Renamed after remote change');
});

it('ignores an event for a different task', function () {
    [$component, $project, $task] = openPanelForTodoTask();
    $other = Task::factory()->create(['project_id' => $project->id, 'status' => TaskStatus::Todo]);

    sendPanelStatusEvent($component, $project, $other->id, TaskStatus::Done->value);

    $component->assertSet('form.status', TaskStatus::Todo->value);
});

it('ignores an event carrying an unknown status value', function () {
    [$component, $project, $task] = openPanelForTodoTask();

    sendPanelStatusEvent($component, $project, $task->id, 'Archived');

    $component->assertSet('form.status', TaskStatus::Todo->value);
});
