<?php

use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Enums\TaskStepStatus;
use App\Exceptions\Companion\InvalidEventSequenceException;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

it('maps plan pending, in_progress, and completed statuses onto matching task steps', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $pendingStep = TaskStep::factory()->for($task)->running()->create(['title' => 'Review requirements', 'position' => 0]);
    $runningStep = TaskStep::factory()->for($task)->create(['title' => 'Implement plan sync', 'position' => 1]);
    $doneStep = TaskStep::factory()->for($task)->running()->create(['title' => 'Verify ACP schema', 'position' => 2]);

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => 'plan',
            'payload' => [
                'entries' => [
                    ['content' => 'Review requirements', 'priority' => 'medium', 'status' => 'pending'],
                    ['content' => 'Implement plan sync', 'priority' => 'high', 'status' => 'in_progress'],
                    ['content' => 'Verify ACP schema', 'priority' => 'high', 'status' => 'completed'],
                ],
            ],
        ],
    ]);

    expect($pendingStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($runningStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($doneStep->fresh()->status)->toBe(TaskStepStatus::Done);
});

it('sets completed_by_run_id only when a matched plan entry becomes done', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $previousRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->completed()->create();
    $currentRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $doneStep = TaskStep::factory()->for($task)->create(['title' => 'Ship endpoint', 'position' => 0]);
    $reopenedStep = TaskStep::factory()->for($task)->done($previousRun)->create(['title' => 'Run suite', 'position' => 1]);
    $pendingStep = TaskStep::factory()->for($task)->create(['title' => 'Check lint', 'position' => 2]);

    app(AppendAgentRunEventsAction::class)($device, $currentRun->id, [
        [
            'sequence' => 1,
            'type' => 'plan',
            'payload' => [
                'entries' => [
                    ['content' => 'Ship endpoint', 'priority' => 'high', 'status' => 'completed'],
                    ['content' => 'Run suite', 'priority' => 'medium', 'status' => 'in_progress'],
                    ['content' => 'Check lint', 'priority' => 'low', 'status' => 'pending'],
                ],
            ],
        ],
    ]);

    expect($doneStep->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($doneStep->fresh()->completed_by_run_id)->toBe($currentRun->id)
        ->and($reopenedStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($reopenedStep->fresh()->completed_by_run_id)->toBe($previousRun->id)
        ->and($pendingStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($pendingStep->fresh()->completed_by_run_id)->toBeNull();
});

it('stores unmatched plan entries as extras on the run without creating or changing steps', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $existingStep = TaskStep::factory()->for($task)->create(['title' => 'Confirmed step', 'position' => 0]);

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => 'plan',
            'payload' => [
                'entries' => [
                    ['content' => 'Confirmed step', 'priority' => 'high', 'status' => 'in_progress'],
                    ['content' => 'Refactor unrelated helper', 'priority' => 'low', 'status' => 'completed'],
                ],
            ],
        ],
    ]);

    expect($task->steps()->count())->toBe(1)
        ->and($existingStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($run->fresh()->plan_extras)->toBe([
            [
                'content' => 'Refactor unrelated helper',
                'priority' => 'low',
                'status' => 'completed',
            ],
        ]);
});

it('matches plan entries to task steps by trimmed case-insensitive title', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $step = TaskStep::factory()->for($task)->create(['title' => 'Write Pest Feature Tests', 'position' => 0]);

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => 'plan',
            'payload' => [
                'entries' => [
                    ['content' => "  write pest feature tests \n", 'priority' => 'high', 'status' => 'completed'],
                ],
            ],
        ],
    ]);

    expect($step->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($step->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($run->fresh()->plan_extras)->toBe([]);
});

it('never changes a step belonging to another task even when the title matches', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $runTask = Task::factory()->for($project)->create();
    $otherTask = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($runTask)->running()->create();

    $ownStep = TaskStep::factory()->for($runTask)->create(['title' => 'Shared title', 'position' => 0]);
    $otherTaskStep = TaskStep::factory()->for($otherTask)->create(['title' => 'Shared title', 'position' => 0]);
    $otherOnlyStep = TaskStep::factory()->for($otherTask)->create(['title' => 'Only on other task', 'position' => 1]);

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => 'plan',
            'payload' => [
                'entries' => [
                    ['content' => 'Shared title', 'priority' => 'high', 'status' => 'completed'],
                    ['content' => 'Only on other task', 'priority' => 'medium', 'status' => 'in_progress'],
                ],
            ],
        ],
    ]);

    expect($ownStep->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($ownStep->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($otherTaskStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($otherTaskStep->fresh()->completed_by_run_id)->toBeNull()
        ->and($otherOnlyStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($run->fresh()->plan_extras)->toBe([
            [
                'content' => 'Only on other task',
                'priority' => 'medium',
                'status' => 'in_progress',
            ],
        ]);
});

it('rejects replaying the same plan event sequence without changing steps a second time', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $step = TaskStep::factory()->for($task)->create(['title' => 'Apply migration', 'position' => 0]);

    $planEvent = [
        'sequence' => 1,
        'type' => 'plan',
        'payload' => [
            'entries' => [
                ['content' => 'Apply migration', 'priority' => 'high', 'status' => 'completed'],
            ],
        ],
    ];

    app(AppendAgentRunEventsAction::class)($device, $run->id, [$planEvent]);

    expect($step->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($step->fresh()->completed_by_run_id)->toBe($run->id);

    // Simulate a state change after the first event so a second application would be observable.
    $step->refresh()->update(['status' => TaskStepStatus::Pending, 'completed_by_run_id' => null]);

    expect(fn () => app(AppendAgentRunEventsAction::class)($device, $run->id, [$planEvent]))
        ->toThrow(InvalidEventSequenceException::class);

    expect($step->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($step->fresh()->completed_by_run_id)->toBeNull()
        ->and(AgentRunEvent::query()->where('agent_run_id', $run->id)->count())->toBe(1);
});

it('never changes a matched step title or position on plan updates', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $firstStep = TaskStep::factory()->for($task)->create(['title' => 'First Confirmed Step', 'position' => 0]);
    $secondStep = TaskStep::factory()->for($task)->create(['title' => 'Second Confirmed Step', 'position' => 1]);

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => 'plan',
            'payload' => [
                'entries' => [
                    ['content' => '  second confirmed step  ', 'priority' => 'high', 'status' => 'completed'],
                    ['content' => '  FIRST confirmed STEP ', 'priority' => 'low', 'status' => 'in_progress'],
                ],
            ],
        ],
    ]);

    expect($firstStep->fresh()->title)->toBe('First Confirmed Step')
        ->and($firstStep->fresh()->position)->toBe(0)
        ->and($firstStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($secondStep->fresh()->title)->toBe('Second Confirmed Step')
        ->and($secondStep->fresh()->position)->toBe(1)
        ->and($secondStep->fresh()->status)->toBe(TaskStepStatus::Done);
});

it('still sets acp_session_title when appending a session_info event', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create();
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create();

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => 'session_info',
            'payload' => ['title' => '  Plan regression title  '],
        ],
    ]);

    expect($run->fresh()->acp_session_title)->toBe('Plan regression title');
});
