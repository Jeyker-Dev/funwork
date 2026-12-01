<?php

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Livewire\Livewire;

test('owner can mount task detail panel and see initial form data', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Initial Title',
        'description' => 'Initial Description',
        'status' => TaskStatus::Todo,
        'priority' => TaskPriority::Medium,
        'due_date' => '2026-11-20',
    ]);
    $task->users()->attach($user->id);

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertOk()
        ->assertSee('Initial Description')
        ->assertSee('Todo')
        ->assertSee('Medium')
        ->assertSet('form.title', 'Initial Title')
        ->assertSet('form.description', 'Initial Description')
        ->assertSet('form.status', TaskStatus::Todo->value)
        ->assertSet('form.priority', TaskPriority::Medium->value)
        ->assertSet('form.dueDate', '2026-11-20')
        ->assertSet('form.assignedUserIds', [$user->id]);
});

test('owner successfully edits task fields in detail panel and changes persist in database', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Old Title',
        'description' => 'Old Description',
        'status' => TaskStatus::Todo,
        'priority' => TaskPriority::Low,
        'due_date' => '2026-10-10',
    ]);

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->set('form.title', 'Updated Task Title')
        ->set('form.description', 'Updated Task Description')
        ->set('form.status', TaskStatus::Done->value)
        ->set('form.priority', TaskPriority::High->value)
        ->set('form.dueDate', '2026-12-31')
        ->set('form.assignedUserIds', [$user->id])
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('tasks', [
        'id' => $task->id,
        'project_id' => $project->id,
        'title' => 'Updated Task Title',
        'description' => 'Updated Task Description',
        'status' => TaskStatus::Done->value,
        'priority' => TaskPriority::High->value,
    ]);

    $task->refresh();
    expect($task->title)->toBe('Updated Task Title')
        ->and($task->description)->toBe('Updated Task Description')
        ->and($task->status)->toBe(TaskStatus::Done)
        ->and($task->priority)->toBe(TaskPriority::High)
        ->and($task->due_date?->format('Y-m-d'))->toBe('2026-12-31')
        ->and($task->users->pluck('id')->all())->toBe([$user->id]);
});

test('submitting invalid status or priority in detail panel fails validation and does not alter record', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Original Task',
        'description' => 'Original Description',
        'status' => TaskStatus::Todo,
        'priority' => TaskPriority::Low,
    ]);

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->set('form.status', 'InvalidStatusValue')
        ->set('form.priority', 'InvalidPriorityValue')
        ->call('save')
        ->assertHasErrors(['form.status', 'form.priority']);

    $task->refresh();
    expect($task->title)->toBe('Original Task')
        ->and($task->status)->toBe(TaskStatus::Todo)
        ->and($task->priority)->toBe(TaskPriority::Low);
});

test('unauthorized user receives 403 forbidden when attempting to mount detail panel', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Protected Task',
        'description' => 'Secret Description',
        'status' => TaskStatus::Todo,
        'priority' => TaskPriority::Medium,
    ]);

    Livewire::actingAs($intruder)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertForbidden();

    $task->refresh();
    expect($task->title)->toBe('Protected Task');
});

test('tasks index page renders successfully via route and component with project sidebar', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get(route('project.tasks', $project));
    $response->assertOk()
        ->assertSee('Tasks')
        ->assertSee('New task')
        ->assertDontSee('Your Tasks,')
        ->assertSee(route('projects.show', ['project' => $project]))
        ->assertSee(route('project.inbox', ['project' => $project]))
        ->assertSee(route('project.tasks', ['project' => $project]))
        ->assertSee(route('project.notebooks', ['project' => $project]))
        ->assertSee(route('project.files', ['project' => $project]));

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.index', ['project' => $project])
        ->assertOk()
        ->assertSee('Tasks')
        ->assertSee('Board')
        ->assertSee('List')
        ->assertDontSee('Organized.');
});

test('show.task route redirects 302 to project.tasks with task query param and enforces authz', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $otherProject = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Redirected Task Check',
        'status' => TaskStatus::Todo,
        'priority' => TaskPriority::Medium,
    ]);
    $otherTask = Task::factory()->create(['project_id' => $otherProject->id]);

    $this->get(route('show.task', [$project, $task]))
        ->assertRedirect(route('login'));

    $this->actingAs($intruder)
        ->get(route('show.task', [$project, $task]))
        ->assertForbidden();

    $this->actingAs($owner)
        ->get(route('show.task', [$project, $otherTask]))
        ->assertNotFound();

    $this->actingAs($owner)
        ->get(route('show.task', [$project, $task]))
        ->assertRedirect(route('project.tasks', ['project' => $project, 'task' => $task->id]));

    $this->actingAs($owner)
        ->get(route('project.tasks', ['project' => $project, 'task' => $task->id]))
        ->assertOk()
        ->assertSee('Redirected Task Check')
        ->assertSee(route('projects.show', ['project' => $project]))
        ->assertSee(route('project.inbox', ['project' => $project]))
        ->assertSee(route('project.tasks', ['project' => $project]))
        ->assertSee(route('project.notebooks', ['project' => $project]))
        ->assertSee(route('project.files', ['project' => $project]));
});

test('owner can delete task from detail panel and cascade task_user rows', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Task to be deleted',
    ]);
    $assignedUser = User::factory()->create();
    $task->users()->attach([$user->id, $assignedUser->id]);

    $this->assertDatabaseHas('tasks', ['id' => $task->id]);
    $this->assertDatabaseHas('task_user', ['task_id' => $task->id, 'user_id' => $user->id]);
    $this->assertDatabaseHas('task_user', ['task_id' => $task->id, 'user_id' => $assignedUser->id]);

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertSee('Delete task')
        ->call('requestDelete')
        ->call('deleteTask')
        ->assertDispatched('task-deleted');

    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
    $this->assertDatabaseMissing('task_user', ['task_id' => $task->id]);
});

test('task detail panel renders markdown html while form preserves raw markdown', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $rawMarkdown = "# Implementation Plan\n\nThis is **crucial**.\n\n```bash\nphp artisan test\n```";

    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Markdown Task',
        'description' => $rawMarkdown,
    ]);

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertOk()
        ->assertSeeHtml('<h1>Implementation Plan</h1>')
        ->assertSeeHtml('<strong>crucial</strong>')
        ->assertSeeHtml('markdown-content')
        ->assertSet('form.description', $rawMarkdown);
});
