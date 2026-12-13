<?php

use App\Actions\AiConversations\StartAiConversationAction;
use App\Exceptions\AiConversations\TaskDoesNotBelongToProjectException;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('starting discuss in ask from a task creates a linked conversation, redirects to ask, and shows the task link in the ask header', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Implement Runs Brief Flow',
    ]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $panel = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertSee('Discuss in Ask')
        ->call('discussInAsk');

    $firstConversation = AiConversation::query()
        ->where('project_id', $project->id)
        ->where('task_id', $task->id)
        ->firstOrFail();

    $panel->assertRedirect(route('project.ask', [$project, $firstConversation]));

    $this->actingAs($owner)
        ->get(route('project.ask', [$project, $firstConversation]))
        ->assertSuccessful()
        ->assertSee('Implement Runs Brief Flow')
        ->assertSee('ask-linked-task-link')
        ->assertSee(route('project.tasks', ['project' => $project, 'task' => $task->id]));

    // A task can have multiple Ask conversations.
    Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->call('discussInAsk');

    expect($task->aiConversations()->count())->toBe(2);
});

test('a conversation cannot be linked to a task from another project', function () {
    $owner = User::factory()->create();
    $projectA = Project::factory()->create(['owner_id' => $owner->id]);
    $projectB = Project::factory()->create(['owner_id' => $owner->id]);
    $taskInB = Task::factory()->create(['project_id' => $projectB->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    expect(fn () => app(StartAiConversationAction::class)($owner, $projectA, task: $taskInB))
        ->toThrow(TaskDoesNotBelongToProjectException::class);

    expect(AiConversation::query()->count())->toBe(0);

    expect(fn () => Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $projectA, 'taskId' => $taskInB->id]))
        ->toThrow(ModelNotFoundException::class);
});

test('another user cannot link a conversation to a task or see the task link in ask', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Private Architecture Task',
    ]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $intruder->id]);

    expect(fn () => app(StartAiConversationAction::class)($intruder, $project, task: $task))
        ->toThrow(AuthorizationException::class);

    Livewire::actingAs($intruder)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertForbidden();

    $conversation = app(StartAiConversationAction::class)($owner, $project, task: $task);

    $this->actingAs($intruder)
        ->get(route('project.ask', [$project, $conversation]))
        ->assertForbidden()
        ->assertDontSee('Private Architecture Task');
});

test('starting an ask conversation without a task still works as before and shows no task link', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $conversation = app(StartAiConversationAction::class)($owner, $project);

    expect($conversation->task_id)->toBeNull()
        ->and($conversation->task)->toBeNull();

    $this->actingAs($owner)
        ->get(route('project.ask', [$project, $conversation]))
        ->assertSuccessful()
        ->assertDontSee('ask-linked-task-link');
});
