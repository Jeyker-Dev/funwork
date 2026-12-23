<?php

use App\Actions\Projects\GetDashboardStatsAction;
use App\Enums\TaskStatus;
use App\Models\InboxItem;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

test('it counts open tasks, today tasks in user timezone, and inbox items via relation', function () {
    $this->travelTo(Carbon::parse('2026-11-04 02:00:00'));

    $user = User::factory()->create([
        'timezone' => 'America/New_York',
    ]);
    $project = Project::factory()->create([
        'owner_id' => $user->id,
    ]);

    // Open task due today in America/New_York (2026-11-03)
    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Todo,
        'due_date' => '2026-11-03 00:00:00',
    ]);

    // Planning task due on another day - counted as open and planning
    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Planning,
        'due_date' => '2026-11-02 00:00:00',
    ]);

    // Open task due on another day
    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Doing,
        'due_date' => '2026-11-01 00:00:00',
    ]);

    // Open task without due date
    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Todo,
        'due_date' => null,
    ]);

    // Done task due today - must be excluded from open and today counts
    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Done,
        'due_date' => '2026-11-03 00:00:00',
    ]);

    // Active inbox items
    InboxItem::factory()->count(2)->create([
        'project_id' => $project->id,
        'user_id' => $user->id,
    ]);

    // Soft-deleted inbox item - must be excluded
    $deletedItem = InboxItem::factory()->create([
        'project_id' => $project->id,
        'user_id' => $user->id,
    ]);
    $deletedItem->delete();

    $stats = (new GetDashboardStatsAction)($project, $user);

    expect($stats->openTasksCount)->toBe(4)
        ->and($stats->todayTasksCount)->toBe(1)
        ->and($stats->inboxCount)->toBe(2)
        ->and($stats->totalTasksCount)->toBe(5)
        ->and($stats->todoTasksCount)->toBe(2)
        ->and($stats->planningTasksCount)->toBe(1)
        ->and($stats->doingTasksCount)->toBe(1)
        ->and($stats->doneTasksCount)->toBe(1)
        ->and($stats->progressPercent)->toBe(20);
});

test('it respects UTC when user has UTC timezone', function () {
    $this->travelTo(Carbon::parse('2026-11-04 02:00:00'));

    $user = User::factory()->create([
        'timezone' => 'UTC',
    ]);
    $project = Project::factory()->create([
        'owner_id' => $user->id,
    ]);

    // In UTC, current day is 2026-11-04
    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Todo,
        'due_date' => '2026-11-04 00:00:00',
    ]);

    Task::factory()->create([
        'project_id' => $project->id,
        'status' => TaskStatus::Todo,
        'due_date' => '2026-11-03 00:00:00',
    ]);

    $stats = (new GetDashboardStatsAction)($project, $user);

    expect($stats->todayTasksCount)->toBe(1)
        ->and($stats->openTasksCount)->toBe(2);
});
