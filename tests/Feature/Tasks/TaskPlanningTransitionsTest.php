<?php

use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\Companion\CancelAgentRunAction;
use App\Actions\Companion\CompleteAgentRunAction;
use App\Actions\Companion\ExpireAgentRunStateAction;
use App\Actions\Companion\FinishAgentRunAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Data\Companion\FinishAgentRunData;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\TaskStatus;
use App\Exceptions\AiConversations\MissingAiConnectionException;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AiConnection;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Livewire\Livewire;

function createReadyDeviceForProject(User $user, Project $project): CompanionDevice
{
    return CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);
}

function recordPlanBlockEvent(AgentRun $run, array $steps): void
{
    $json = json_encode(['steps' => $steps], JSON_THROW_ON_ERROR);

    AgentRunEvent::query()->create([
        'agent_run_id' => $run->id,
        'sequence' => 1,
        'type' => 'message',
        'payload' => ['text' => "Done.\n\n```keystone-plan\n{$json}\n```"],
        'created_at' => now(),
    ]);
}

it('moves a Todo task to Planning and updates status_changed_at when opening a task discussion in Ask', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $earlier = now()->subHours(2);
    $task = Task::factory()->for($project)->create([
        'status' => TaskStatus::Todo,
        'status_changed_at' => $earlier,
    ]);

    app(StartAiConversationAction::class)($owner, $project, task: $task);

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Planning)
        ->and($fresh->status_changed_at?->equalTo(now()))->toBeTrue();
});

it('leaves non-Todo tasks unchanged when opening a task discussion in Ask', function (TaskStatus $initialStatus) {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $earlier = now()->subHours(3);
    $task = Task::factory()->for($project)->create([
        'status' => $initialStatus,
        'status_changed_at' => $earlier,
    ]);

    app(StartAiConversationAction::class)($owner, $project, task: $task);

    $fresh = $task->fresh();
    expect($fresh->status)->toBe($initialStatus)
        ->and($fresh->status_changed_at?->equalTo($earlier))->toBeTrue();
})->with([
    'planning' => [TaskStatus::Planning],
    'doing' => [TaskStatus::Doing],
    'done' => [TaskStatus::Done],
]);

it('does not move a Todo task to Planning if starting the Ask conversation fails', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create(['status' => TaskStatus::Todo]);

    expect(fn () => app(StartAiConversationAction::class)($owner, $project, task: $task))
        ->toThrow(MissingAiConnectionException::class);

    expect($task->fresh()->status)->toBe(TaskStatus::Todo);
});

it('moves a task to Doing and updates status_changed_at when starting a run', function (TaskStatus $initialStatus) {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $earlier = now()->subHours(2);
    $task = Task::factory()->for($project)->create([
        'status' => $initialStatus,
        'status_changed_at' => $earlier,
    ]);

    app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Doing)
        ->and($fresh->status_changed_at?->equalTo(now()))->toBeTrue();
})->with([
    'todo' => [TaskStatus::Todo],
    'planning' => [TaskStatus::Planning],
    'done' => [TaskStatus::Done],
]);

it('preserves status_changed_at when starting a run for a task already in Doing', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $earlier = now()->subHours(2);
    $task = Task::factory()->for($project)->create([
        'status' => TaskStatus::Doing,
        'status_changed_at' => $earlier,
    ]);

    app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Doing)
        ->and($fresh->status_changed_at?->equalTo($earlier))->toBeTrue();
});

it('moves the task to Done when a run finishes with every plan step completed', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $task = Task::factory()->for($project)->create([
        'status' => TaskStatus::Doing,
        'status_changed_at' => now()->subHour(),
    ]);
    TaskStep::factory()->create(['task_id' => $task->id, 'title' => 'Add migration', 'position' => 1]);
    TaskStep::factory()->create(['task_id' => $task->id, 'title' => 'Write feature tests', 'position' => 2]);

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create([
        'agent' => AgentKind::ClaudeCode,
    ]);
    recordPlanBlockEvent($run, [
        ['title' => 'Add migration', 'status' => 'completed'],
        ['title' => 'Write feature tests', 'status' => 'completed'],
    ]);

    app(FinishAgentRunAction::class)($device, $run->id, new FinishAgentRunData(status: AgentRunStatus::Completed));

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Done)
        ->and($fresh->status_changed_at?->equalTo(now()))->toBeTrue()
        ->and($fresh->completed_at?->equalTo(now()))->toBeTrue()
        ->and($fresh->isReadyToReview())->toBeFalse();
});

it('moves the task to Done when finishing a waiting run from the web with every plan step completed', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $task = Task::factory()->for($project)->create([
        'status' => TaskStatus::Doing,
        'status_changed_at' => now()->subHour(),
    ]);
    TaskStep::factory()->done()->create(['task_id' => $task->id, 'title' => 'Ship feature', 'position' => 1]);

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
        'agent' => AgentKind::Antigravity,
    ]);
    recordPlanBlockEvent($run, [
        ['title' => 'Ship feature', 'status' => 'completed'],
    ]);

    app(CompleteAgentRunAction::class)($owner, $run);

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Done)
        ->and($fresh->status_changed_at?->equalTo(now()))->toBeTrue();
});

it('keeps the task in Doing and marks it ready to review when a run completes with incomplete or missing steps', function (bool $hasSteps, bool $withWarning) {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $task = Task::factory()->for($project)->create(['status' => TaskStatus::Doing]);

    if ($hasSteps) {
        TaskStep::factory()->create(['task_id' => $task->id, 'title' => 'First step', 'position' => 1]);
        TaskStep::factory()->create(['task_id' => $task->id, 'title' => 'Second step', 'position' => 2]);
    }

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create([
        'agent' => AgentKind::ClaudeCode,
    ]);

    if ($hasSteps && ! $withWarning) {
        recordPlanBlockEvent($run, [
            ['title' => 'First step', 'status' => 'completed'],
            ['title' => 'Second step', 'status' => 'in_progress'],
        ]);
    }

    app(FinishAgentRunAction::class)($device, $run->id, new FinishAgentRunData(status: AgentRunStatus::Completed));

    $fresh = $task->fresh()->load('latestAgentRun');
    expect($fresh->status)->toBe(TaskStatus::Doing)
        ->and($fresh->isReadyToReview())->toBeTrue();
})->with([
    'incomplete step' => [true, false],
    'missing keystone-plan block' => [true, true],
    'task without steps' => [false, false],
]);

it('shows Ready to review as a derived badge on board, list, and detail panel and clears it on new run or status change', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $task = Task::factory()->for($project)->create([
        'title' => 'Verify review badge',
        'status' => TaskStatus::Doing,
    ]);
    TaskStep::factory()->create(['task_id' => $task->id, 'title' => 'Finish docs', 'position' => 1]);

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

    Livewire::actingAs($owner)
        ->test('projects.tasks.task-board', ['project' => $project])
        ->assertSee('Verify review badge')
        ->assertSee('Ready to review');

    Livewire::actingAs($owner)
        ->test('projects.tasks.task-board', ['project' => $project, 'view' => 'list'])
        ->assertSee('Verify review badge')
        ->assertSee('Ready to review');

    Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertSee('Ready to review');

    app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);
    expect($task->fresh()->load('latestAgentRun')->isReadyToReview())->toBeFalse();

    $task->changeStatus(TaskStatus::Planning);
    expect($task->fresh()->load('latestAgentRun')->isReadyToReview())->toBeFalse();
});

it('moves the task back to Planning when a run fails or is cancelled', function (AgentRunStatus $terminalStatus) {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $task = Task::factory()->for($project)->create([
        'status' => TaskStatus::Doing,
        'status_changed_at' => now()->subHour(),
    ]);
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    app(FinishAgentRunAction::class)($device, $run->id, new FinishAgentRunData(status: $terminalStatus));

    $fresh = $task->fresh();
    expect($fresh->status)->toBe(TaskStatus::Planning)
        ->and($fresh->status_changed_at?->equalTo(now()))->toBeTrue();
})->with([
    'failed' => [AgentRunStatus::Failed],
    'cancelled' => [AgentRunStatus::Cancelled],
]);

it('keeps the task in Doing when cancellation is only requested', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = createReadyDeviceForProject($owner, $project);
    $task = Task::factory()->for($project)->create(['status' => TaskStatus::Doing]);
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    app(CancelAgentRunAction::class)($owner, $run);

    expect($task->fresh()->status)->toBe(TaskStatus::Doing);
});

it('moves the task back to Planning when an active run fails due to device expiry, but leaves ClosedForInactivity tasks untouched', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $offlineDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now()->subMinutes(10),
        'linked_project_ids' => [$project->id],
    ]);
    $onlineDevice = createReadyDeviceForProject($owner, $project);

    $offlineTask = Task::factory()->for($project)->create([
        'status' => TaskStatus::Doing,
        'status_changed_at' => now()->subHour(),
    ]);
    AgentRun::factory()->for($owner)->for($offlineDevice)->for($project)->for($offlineTask)->running()->create();

    $waitingTask = Task::factory()->for($project)->create([
        'status' => TaskStatus::Doing,
        'status_changed_at' => now()->subHour(),
    ]);
    AgentRun::factory()->for($owner)->for($onlineDevice)->for($project)->for($waitingTask)->waitingForUser()->create([
        'waiting_since' => now()->subMinutes((int) config('companion.waiting_timeout_minutes') + 5),
    ]);

    app(ExpireAgentRunStateAction::class)();

    expect($offlineTask->fresh()->status)->toBe(TaskStatus::Planning)
        ->and($offlineTask->fresh()->status_changed_at?->equalTo(now()))->toBeTrue()
        ->and($waitingTask->fresh()->status)->toBe(TaskStatus::Doing);
});
