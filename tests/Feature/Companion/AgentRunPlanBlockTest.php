<?php

use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Actions\Companion\Support\AgentRunPlanBlock;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentRunReply;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

function createPlanBlockRunContext(AgentKind $agent): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Implement plan block sync',
        'description' => 'Sync task steps from final agent text.',
    ]);

    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [
                ['name' => $agent->toCompanionAgentCli()->value, 'version' => '1.0.0'],
            ],
        ]);

    return [$user, $project, $task, $device, $plainToken];
}

it('applies matching steps from a valid keystone-plan block when a non-ACP-plan run finishes', function (AgentKind $agent): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext($agent);

    $stepOne = TaskStep::factory()->for($task)->create(['title' => 'Analyze codebase', 'position' => 0]);
    $stepTwo = TaskStep::factory()->for($task)->create(['title' => 'Write tests', 'position' => 1]);
    $stepThree = TaskStep::factory()->for($task)->running()->create(['title' => 'Run linter', 'position' => 2]);

    $run = app(StartAgentRunAction::class)($user, $task, $device, $agent);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.show', ['run' => $run->id]))
        ->assertSuccessful()
        ->assertJsonPath('run.prompt', $run->formattedPrompt());

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 1, 'type' => 'message', 'payload' => ['text' => 'Checking files first.']],
                ['sequence' => 2, 'type' => 'tool_call', 'payload' => ['toolCallId' => 'call-1', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed']],
                ['sequence' => 3, 'type' => 'message', 'payload' => ['text' => "All done.\n\n```keystone-plan\n{\n  \"steps\": [\n    {\"title\": \"  analyze codebase \", \"status\": \"completed\"},\n    {\"title\": \"Write tests\", \"status\": \"in_progress\"},\n"]],
                ['sequence' => 4, 'type' => 'message', 'payload' => ['content' => ['text' => "    {\"title\": \"Run linter\", \"status\": \"pending\"}\n  ]\n}\n```"]]],
                ['sequence' => 5, 'type' => 'usage', 'payload' => ['total_tokens' => 420]],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
            'stop_reason' => 'end_turn',
        ])
        ->assertSuccessful();

    expect($stepOne->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($stepOne->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($stepTwo->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($stepTwo->fresh()->completed_by_run_id)->toBeNull()
        ->and($stepThree->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($run->fresh()->plan_extras)->toBe([])
        ->and($run->fresh()->plan_warning)->toBeNull();
})->with([
    'antigravity' => [AgentKind::Antigravity],
    'claude-code' => [AgentKind::ClaudeCode],
]);

it('applies a valid keystone-plan block when a run moves to waiting for user', function (): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::Antigravity);

    $stepOne = TaskStep::factory()->for($task)->create(['title' => 'Draft architecture', 'position' => 0]);
    $stepTwo = TaskStep::factory()->for($task)->create(['title' => 'Implement changes', 'position' => 1]);

    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                [
                    'sequence' => 1,
                    'type' => 'message',
                    'payload' => [
                        'text' => "Waiting on your confirmation.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Draft architecture\",\"status\":\"completed\"},{\"title\":\"Implement changes\",\"status\":\"in_progress\"}]}\n```",
                    ],
                ],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.waiting', ['run' => $run->id]))
        ->assertSuccessful();

    expect($stepOne->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($stepOne->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($stepTwo->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($run->fresh()->plan_warning)->toBeNull();
});

it('stores unmatched titles from a valid keystone-plan block into plan_extras without creating task steps', function (): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::ClaudeCode);

    $confirmedStep = TaskStep::factory()->for($task)->create(['title' => 'Confirmed step', 'position' => 0]);
    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::ClaudeCode);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                [
                    'sequence' => 1,
                    'type' => 'message',
                    'payload' => [
                        'text' => "Completed.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Confirmed step\",\"status\":\"completed\"},{\"title\":\"Refactor helper\",\"status\":\"in_progress\",\"priority\":\"low\"}]}\n```",
                    ],
                ],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertSuccessful();

    expect($task->steps()->count())->toBe(1)
        ->and($confirmedStep->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($run->fresh()->plan_extras)->toBe([
            [
                'content' => 'Refactor helper',
                'priority' => 'low',
                'status' => 'in_progress',
            ],
        ])
        ->and($run->fresh()->plan_warning)->toBeNull();
});

it('leaves all steps and plan_extras untouched and stores a short reason when the block is missing or response has no text', function (?string $messageText): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::Antigravity);

    $step = TaskStep::factory()->for($task)->running()->create(['title' => 'Run tests', 'position' => 0]);
    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);
    $run->update([
        'plan_extras' => [
            ['content' => 'Existing extra', 'priority' => null, 'status' => 'pending'],
        ],
    ]);

    if ($messageText !== null) {
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
                'events' => [
                    ['sequence' => 1, 'type' => 'message', 'payload' => ['text' => $messageText]],
                ],
            ])
            ->assertCreated();
    }

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertSuccessful();

    $freshRun = $run->fresh();

    expect($step->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($step->fresh()->completed_by_run_id)->toBeNull()
        ->and($freshRun->plan_extras)->toBe([
            ['content' => 'Existing extra', 'priority' => null, 'status' => 'pending'],
        ])
        ->and($freshRun->plan_warning)->not->toBeNull()
        ->and(mb_strlen((string) $freshRun->plan_warning))->toBeLessThanOrEqual(AgentRun::MAX_PLAN_WARNING_LENGTH);
})->with([
    'plain text without block' => ['I finished the task without adding a step block.'],
    'empty text after permission denial' => [null],
]);

it('leaves all steps and plan_extras untouched (all or nothing) and stores a short reason when the block format is invalid', function (string $invalidResponse): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::ClaudeCode);

    $firstStep = TaskStep::factory()->for($task)->create(['title' => 'First step', 'position' => 0]);
    $secondStep = TaskStep::factory()->for($task)->running()->create(['title' => 'Second step', 'position' => 1]);
    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::ClaudeCode);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 1, 'type' => 'message', 'payload' => ['text' => $invalidResponse]],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertSuccessful();

    $freshRun = $run->fresh();

    expect($firstStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($firstStep->fresh()->completed_by_run_id)->toBeNull()
        ->and($secondStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($freshRun->plan_extras)->toBeNull()
        ->and($freshRun->plan_warning)->not->toBeNull()
        ->and(mb_strlen((string) $freshRun->plan_warning))->toBeLessThanOrEqual(AgentRun::MAX_PLAN_WARNING_LENGTH);
})->with([
    'unclosed fence' => ["Done.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"}]}"],
    'trailing prose after block' => ["Done.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"}]}\n```\n\nLet me know if you need more."],
    'malformed json' => ["Done.\n\n```keystone-plan\n{not-json}\n```"],
    'empty steps list' => ["Done.\n\n```keystone-plan\n{\"steps\":[]}\n```"],
    'one invalid status mixed with valid entry' => ["Done.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"},{\"title\":\"Second step\",\"status\":\"done\"}]}\n```"],
    'empty title mixed with valid entry' => ["Done.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"},{\"title\":\"   \",\"status\":\"in_progress\"}]}\n```"],
]);

it('clears an earlier plan_warning once a follow-up turn supplies a valid block and ignores stale earlier-turn blocks', function (): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::Antigravity);

    $step = TaskStep::factory()->for($task)->create(['title' => 'Verify turn recovery', 'position' => 0]);
    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);

    // Turn 1: missing block -> WaitingForUser records warning.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 1, 'type' => 'message', 'payload' => ['text' => 'Need clarification first.']],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.waiting', ['run' => $run->id]))
        ->assertSuccessful();

    expect($run->fresh()->plan_warning)->not->toBeNull()
        ->and($step->fresh()->status)->toBe(TaskStepStatus::Pending);

    // Turn 2: user replies, agent answers with a valid block -> warning cleared and step updated.
    AgentRunReply::factory()->for($run)->for($user)->create(['body' => 'Proceed.']);
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.replies', ['run' => $run->id]))
        ->assertSuccessful();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 2, 'type' => 'tool_call', 'payload' => ['toolCallId' => 'c1', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed']],
                ['sequence' => 3, 'type' => 'message', 'payload' => ['text' => "Done.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Verify turn recovery\",\"status\":\"completed\"}]}\n```"]],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertSuccessful();

    expect($step->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($step->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($run->fresh()->plan_warning)->toBeNull();
});

it('sets plan_warning without reverting prior turn steps when a follow-up turn omits the block', function (): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::ClaudeCode);

    $step = TaskStep::factory()->for($task)->create(['title' => 'Keep progress', 'position' => 0]);
    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::ClaudeCode);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 1, 'type' => 'message', 'payload' => ['text' => "Halfway done.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Keep progress\",\"status\":\"in_progress\"}]}\n```"]],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.waiting', ['run' => $run->id]))
        ->assertSuccessful();

    expect($step->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($run->fresh()->plan_warning)->toBeNull();

    AgentRunReply::factory()->for($run)->for($user)->create(['body' => 'Finish up.']);
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.runs.replies', ['run' => $run->id]))
        ->assertSuccessful();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                ['sequence' => 2, 'type' => 'tool_call', 'payload' => ['toolCallId' => 'c2', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed']],
                ['sequence' => 3, 'type' => 'message', 'payload' => ['text' => 'All finished, forgot the block.']],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertSuccessful();

    expect($step->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($run->fresh()->plan_warning)->not->toBeNull();
});

it('keeps native ACP plan updates working without requiring a text block (regression)', function (AgentKind $agent): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext($agent);

    $step = TaskStep::factory()->for($task)->create(['title' => 'Native ACP step', 'position' => 0]);
    $run = app(StartAgentRunAction::class)($user, $task, $device, $agent);

    app(AppendAgentRunEventsAction::class)($device, $run->id, [
        [
            'sequence' => 1,
            'type' => AgentRunEvent::TYPE_PLAN,
            'payload' => [
                'entries' => [
                    ['content' => 'Native ACP step', 'priority' => 'high', 'status' => 'completed'],
                    ['content' => 'Native extra item', 'priority' => 'low', 'status' => 'in_progress'],
                ],
            ],
        ],
        [
            'sequence' => 2,
            'type' => 'message',
            'payload' => ['text' => 'Completed without any fenced keystone-plan block.'],
        ],
    ]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
        ])
        ->assertSuccessful();

    expect($step->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($step->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($run->fresh()->plan_extras)->toBe([
            ['content' => 'Native extra item', 'priority' => 'low', 'status' => 'in_progress'],
        ])
        ->and($run->fresh()->plan_warning)->toBeNull();
})->with([
    'opencode' => [AgentKind::OpenCode],
    'codex' => [AgentKind::Codex],
    'antigravity sending ACP plan' => [AgentKind::Antigravity],
]);

it('applies a keystone-plan block whose closing fence follows the JSON on the same line', function (): void {
    [$user, $project, $task, $device, $plainToken] = createPlanBlockRunContext(AgentKind::Antigravity);

    $stepOne = TaskStep::factory()->for($task)->create(['title' => 'Read the README', 'position' => 0]);
    $stepTwo = TaskStep::factory()->for($task)->create(['title' => 'Add a short section', 'position' => 1]);

    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.events.store', ['run' => $run->id]), [
            'events' => [
                [
                    'sequence' => 1,
                    'type' => 'message',
                    'payload' => [
                        'text' => "Updated the README.\n\n```keystone-plan\n{\n  \"steps\": [\n    {\"title\": \"Read the README\", \"status\": \"completed\"},\n    {\"title\": \"Add a short section\", \"status\": \"completed\"}\n  ]\n}```",
                    ],
                ],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.runs.waiting', ['run' => $run->id]))
        ->assertSuccessful();

    expect($stepOne->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($stepTwo->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($run->fresh()->plan_warning)->toBeNull();
});

it('tells the agent to copy step titles exactly and not translate them into its reply language', function (): void {
    $prompt = app(AgentRunPlanBlock::class)->appendToPrompt('Base prompt.', ['Leer el README', 'Revisar el resultado']);

    expect($prompt)->toContain('Copy each step title exactly as written above')
        ->and($prompt)->toContain('Do not translate or rephrase step titles');
});
