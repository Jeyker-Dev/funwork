<?php

use App\Mcp\Servers\KeystoneServer;
use App\Mcp\Tools\UpdateTaskTitleTool;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;

test('update_task_title renames the task for the project owner', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Original title',
    ]);

    KeystoneServer::actingAs($user)
        ->tool(UpdateTaskTitleTool::class, [
            'task_id' => $task->id,
            'title' => 'Renamed title',
        ])
        ->assertOk()
        ->assertSee('Renamed title');

    expect($task->fresh()->title)->toBe('Renamed title');
});

test('update_task_title rejects unauthenticated requests and leaves the title unchanged', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Original title',
    ]);

    KeystoneServer::tool(UpdateTaskTitleTool::class, [
        'task_id' => $task->id,
        'title' => 'Renamed without auth',
    ])
        ->assertHasErrors(['Unauthenticated.']);

    expect($task->fresh()->title)->toBe('Original title');
});

test('update_task_title returns Task not found when task does not exist', function () {
    $user = User::factory()->create();

    KeystoneServer::actingAs($user)
        ->tool(UpdateTaskTitleTool::class, [
            'task_id' => 999999,
            'title' => 'Renamed title',
        ])
        ->assertHasErrors(['Task not found.']);
});

test('update_task_title rejects renaming a task owned by another user and leaves the title unchanged', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Original title',
    ]);

    KeystoneServer::actingAs($otherUser)
        ->tool(UpdateTaskTitleTool::class, [
            'task_id' => $task->id,
            'title' => 'Hacked title',
        ])
        ->assertHasErrors(['You are not authorized to update this task.']);

    expect($task->fresh()->title)->toBe('Original title');
});

test('update_task_title rejects a title longer than 255 characters', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Original title',
    ]);

    KeystoneServer::actingAs($user)
        ->tool(UpdateTaskTitleTool::class, [
            'task_id' => $task->id,
            'title' => str_repeat('a', 256),
        ])
        ->assertHasErrors();

    expect($task->fresh()->title)->toBe('Original title');
});
