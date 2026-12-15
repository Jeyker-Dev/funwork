<?php

use App\Actions\Auth\CreateApiTokenAction;
use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Actions\Companion\CancelAgentRunAction;
use App\Actions\Companion\DecideAgentRunPermissionAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentKind;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;

function createPairedRunFor(User $user, ?Project $project = null, ?Task $task = null): array
{
    $project ??= Project::factory()->for($user, 'owner')->create();
    $task ??= Task::factory()->for($project)->create([
        'title' => 'Refactor billing summary',
        'description' => 'Extract totals helper.',
    ]);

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

    return [$device, $plainToken, $run, $project, $task];
}

it('returns run details scoped to the owning device', function () {
    $user = User::factory()->create();
    [$device, $plainToken, $run, $project, $task] = createPairedRunFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.show', ['run' => $run->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'run' => [
                'id' => $run->id,
                'agent' => AgentKind::Antigravity->value,
                'status' => AgentRunStatus::Pending->value,
                'project_id' => $project->id,
                'branch_name' => AgentRun::BRANCH_PREFIX.$run->id,
                'prompt' => "Refactor billing summary\n\nExtract totals helper.",
                'task' => [
                    'id' => $task->id,
                    'title' => 'Refactor billing summary',
                    'description' => 'Extract totals helper.',
                ],
            ],
        ]);
});

it('returns 404 on every companion run endpoint for another device run and 401 for revoked or invalid tokens', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    [$deviceA, $tokenA, $runA] = createPairedRunFor($userA);
    [, $tokenB] = createPairedRunFor($userB);
    $apiToken = app(CreateApiTokenAction::class)($userA, 'MCP Client')->plainTextToken;

    $endpoints = [
        ['GET', route('companion.runs.show', ['run' => $runA->id]), []],
        ['POST', route('companion.runs.events.store', ['run' => $runA->id]), ['events' => [['sequence' => 1, 'type' => 'message', 'payload' => ['text' => 'hi']]]]],
        ['POST', route('companion.runs.permissions.store', ['run' => $runA->id]), [
            'acp_request_id' => 'req-1',
            'title' => 'Run tests',
            'kind' => 'execute',
            'options' => [['optionId' => 'allow', 'name' => 'Allow', 'kind' => 'allow_once']],
        ]],
        ['GET', route('companion.runs.permissions.decisions', ['run' => $runA->id]), []],
        ['POST', route('companion.runs.waiting', ['run' => $runA->id]), []],
        ['GET', route('companion.runs.replies', ['run' => $runA->id]), []],
        ['POST', route('companion.runs.finish', ['run' => $runA->id]), ['status' => AgentRunStatus::Completed->value]],
    ];

    foreach ($endpoints as [$method, $url, $payload]) {
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->json($method, $url, $payload)
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$apiToken)
            ->json($method, $url, $payload)
            ->assertUnauthorized();
    }

    app(RevokeCompanionDeviceAction::class)($userA, $deviceA);

    foreach ($endpoints as [$method, $url, $payload]) {
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->json($method, $url, $payload)
            ->assertUnauthorized();
    }
});

it('appends ordered event batches, moves run to Running on first event, and rejects out-of-order or oversized payloads', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    [, $plainToken, $run] = createPairedRunFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 1, 'type' => 'session_info', 'payload' => ['title' => 'Refactoring billing summary']],
                ['sequence' => 2, 'type' => 'thought', 'payload' => ['text' => 'Inspecting existing helper.']],
                ['sequence' => 3, 'type' => 'tool_call', 'payload' => ['name' => 'run_command', 'status' => 'running']],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('run_status', AgentRunStatus::Running->value)
        ->assertJsonPath('last_sequence', 3);

    $freshRun = $run->fresh();
    $persistedEvents = AgentRunEvent::query()->where('agent_run_id', $run->id)->orderBy('sequence')->get();

    expect($freshRun->status)->toBe(AgentRunStatus::Running)
        ->and($freshRun->started_at->equalTo(now()))->toBeTrue()
        ->and($freshRun->acp_session_title)->toBe('Refactoring billing summary')
        ->and($persistedEvents->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($persistedEvents[1]->payload)->toBe(['text' => 'Inspecting existing helper.']);

    // Duplicate sequence against persisted events rejected.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 3, 'type' => 'message', 'payload' => ['text' => 'duplicate']],
            ],
        ])
        ->assertUnprocessable();

    // Non-increasing sequence within the same batch rejected atomically.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 4, 'type' => 'message', 'payload' => ['text' => 'ok']],
                ['sequence' => 4, 'type' => 'message', 'payload' => ['text' => 'repeat']],
            ],
        ])
        ->assertUnprocessable();

    expect(AgentRunEvent::query()->where('agent_run_id', $run->id)->count())->toBe(3);

    // Oversized event payload rejected.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 4, 'type' => 'message', 'payload' => ['text' => str_repeat('a', AgentRunEvent::MAX_EVENT_PAYLOAD_BYTES + 100)]],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('events.0.payload');
});

it('reports a permission request, transitions to AwaitingApproval, and delivers each decision plus cancel_requested once', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    [, $plainToken, $run] = createPairedRunFor($user);

    $reportResponse = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.permissions.store', ['run' => $run->id]), [
            'acp_request_id' => 'req-42',
            'title' => 'php artisan test --compact',
            'kind' => 'execute',
            'options' => [
                ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
                ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('permission.acp_request_id', 'req-42')
        ->assertJsonPath('permission.status', AgentPermissionStatus::Pending->value);

    expect($run->fresh()->status)->toBe(AgentRunStatus::AwaitingApproval);

    // Before decision: decisions array is empty, cancel_requested is false.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.permissions.decisions', ['run' => $run->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'cancel_requested' => false,
            'decisions' => [],
        ]);

    $permission = AgentRunPermission::query()->findOrFail($reportResponse->json('permission.id'));
    app(DecideAgentRunPermissionAction::class)($user, $permission, 'allow');

    $firstPoll = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.permissions.decisions', ['run' => $run->id]))
        ->assertSuccessful();

    expect($firstPoll->json('cancel_requested'))->toBeFalse()
        ->and($firstPoll->json('decisions'))->toHaveCount(1)
        ->and($firstPoll->json('decisions.0.id'))->toBe($permission->id)
        ->and($firstPoll->json('decisions.0.acp_request_id'))->toBe('req-42')
        ->and($firstPoll->json('decisions.0.status'))->toBe(AgentPermissionStatus::Allowed->value)
        ->and($firstPoll->json('decisions.0.chosen_option_id'))->toBe('allow')
        ->and($run->fresh()->status)->toBe(AgentRunStatus::Running);

    // Second poll does not deliver the same decision again.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.permissions.decisions', ['run' => $run->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'cancel_requested' => false,
            'decisions' => [],
        ]);

    // Owner cancels run; decisions endpoint surfaces cancel_requested.
    app(CancelAgentRunAction::class)($user, $run->fresh());

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.permissions.decisions', ['run' => $run->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'cancel_requested' => true,
            'decisions' => [],
        ]);
});

it('finishes a run across terminal statuses and truncates diff at MAX_DIFF_BYTES', function (string $terminalStatusValue) {
    $this->freezeSecond();

    $terminalStatus = AgentRunStatus::from($terminalStatusValue);

    $user = User::factory()->create();
    [, $plainToken, $run] = createPairedRunFor($user);

    $oversizedDiff = str_repeat('+', AgentRun::MAX_DIFF_BYTES + 500);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => $terminalStatus->value,
            'stop_reason' => $terminalStatus === AgentRunStatus::Cancelled ? 'cancelled' : 'end_turn',
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 450],
            'diff_stat' => ['files_changed' => 2, 'insertions' => 25, 'deletions' => 4],
            'diff' => $oversizedDiff,
            'failure_reason' => $terminalStatus === AgentRunStatus::Failed ? 'Process exited 1' : null,
        ])
        ->assertSuccessful()
        ->assertJsonPath('run.status', $terminalStatus->value);

    $finishedRun = $run->fresh();

    expect($finishedRun->status)->toBe($terminalStatus)
        ->and(strlen((string) $finishedRun->diff))->toBe(AgentRun::MAX_DIFF_BYTES)
        ->and($finishedRun->usage)->toBe(['input_tokens' => 1200, 'output_tokens' => 450])
        ->and($finishedRun->diff_stat)->toBe(['files_changed' => 2, 'insertions' => 25, 'deletions' => 4])
        ->and($finishedRun->finished_at->equalTo(now()))->toBeTrue();

    // Cannot finish an already finished run.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertConflict();
})->with([
    'completed' => ['completed'],
    'failed' => ['failed'],
    'cancelled' => ['cancelled'],
]);

it('allows 2-second polling on companion run endpoints and rate limits per device above the threshold', function () {
    $user = User::factory()->create();
    [, $plainTokenA, $runA] = createPairedRunFor($user);
    [, $plainTokenB, $runB] = createPairedRunFor($user);

    // 2-second polling is 30/min; verify at least 35 succeed easily.
    for ($attempt = 1; $attempt <= 35; $attempt++) {
        $this->withHeader('Authorization', 'Bearer '.$plainTokenA)
            ->getJson(route('companion.runs.permissions.decisions', ['run' => $runA->id]))
            ->assertSuccessful();
    }

    for ($attempt = 36; $attempt <= AppendAgentRunEventsAction::MAX_ATTEMPTS_PER_MINUTE; $attempt++) {
        $this->withHeader('Authorization', 'Bearer '.$plainTokenA)
            ->getJson(route('companion.runs.permissions.decisions', ['run' => $runA->id]))
            ->assertSuccessful();
    }

    $this->withHeader('Authorization', 'Bearer '.$plainTokenA)
        ->getJson(route('companion.runs.permissions.decisions', ['run' => $runA->id]))
        ->assertTooManyRequests();

    $this->withHeader('Authorization', 'Bearer '.$plainTokenB)
        ->getJson(route('companion.runs.permissions.decisions', ['run' => $runB->id]))
        ->assertSuccessful();
});
