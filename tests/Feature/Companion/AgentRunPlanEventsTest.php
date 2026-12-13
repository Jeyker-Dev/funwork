<?php

use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\TaskStepStatus;
use App\Models\AgentRunEvent;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

it('accepts plan events through the companion endpoint, updates matching steps, stores extras, and rejects replays', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $stepOne = TaskStep::factory()->for($task)->create(['title' => 'Analyze codebase', 'position' => 0]);
    $stepTwo = TaskStep::factory()->for($task)->create(['title' => 'Write tests', 'position' => 1]);

    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);

    $planPayload = [
        'events' => [
            [
                'sequence' => 1,
                'type' => 'session_info',
                'payload' => ['title' => 'Implementing plan sync'],
            ],
            [
                'sequence' => 2,
                'type' => 'plan',
                'payload' => [
                    'entries' => [
                        ['content' => '  analyze codebase  ', 'priority' => 'high', 'status' => 'completed'],
                        ['content' => 'Write tests', 'priority' => 'high', 'status' => 'in_progress'],
                        ['content' => 'Document edge case', 'priority' => 'low', 'status' => 'pending'],
                    ],
                ],
            ],
        ],
    ];

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), $planPayload)
        ->assertCreated()
        ->assertJsonPath('appended', 2)
        ->assertJsonPath('last_sequence', 2)
        ->assertJsonPath('run_status', AgentRunStatus::Running->value);

    expect($run->fresh()->acp_session_title)->toBe('Implementing plan sync')
        ->and($stepOne->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($stepOne->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($stepTwo->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($stepTwo->fresh()->completed_by_run_id)->toBeNull()
        ->and($run->fresh()->plan_extras)->toBe([
            ['content' => 'Document edge case', 'priority' => 'low', 'status' => 'pending'],
        ]);

    // Replaying the same sequence returns 422 and leaves steps untouched.
    $stepOne->refresh()->update(['status' => TaskStepStatus::Pending, 'completed_by_run_id' => null]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [$planPayload['events'][1]],
        ])
        ->assertUnprocessable();

    expect($stepOne->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($stepOne->fresh()->completed_by_run_id)->toBeNull()
        ->and(AgentRunEvent::query()->where('agent_run_id', $run->id)->count())->toBe(2);
});
