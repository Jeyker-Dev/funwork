<?php

use App\Enums\AgentKind;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

it('returns the RunBrief snapshot content from formattedPrompt without altering stored citations and steps', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Original task title',
        'description' => 'Original task description',
    ]);

    $snapshot = [
        'run_brief_id' => 42,
        'ai_conversation_id' => 9,
        'content' => 'Confirmed brief execution instructions.',
        'sources' => [101, 102],
        'confirmed_at' => '2026-12-12T10:00:00+00:00',
        'acceptance_criteria' => '- [ ] Keep citations and steps',
        'steps' => [
            ['title' => 'Step one', 'position' => 0, 'status' => 'pending'],
        ],
    ];

    $run = AgentRun::factory()->for($user)->for($project)->for($task)->create([
        'brief' => $snapshot,
    ]);

    expect($run->formattedPrompt())->toBe('Confirmed brief execution instructions.')
        ->and($run->toCompanionRunArray()['prompt'])->toBe('Confirmed brief execution instructions.')
        ->and($run->fresh()->brief)->toBe($snapshot);
});

it('returns task title and description from formattedPrompt when there is no brief snapshot', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();

    $taskWithDescription = Task::factory()->for($project)->create([
        'title' => 'Export CSV',
        'description' => 'Stream rows cleanly.',
    ]);
    $taskWithoutDescription = Task::factory()->for($project)->create([
        'title' => 'Title only task',
        'description' => null,
    ]);

    $runWithDescription = AgentRun::factory()->for($user)->for($project)->for($taskWithDescription)->create([
        'brief' => null,
    ]);
    $runWithoutDescription = AgentRun::factory()->for($user)->for($project)->for($taskWithoutDescription)->create([
        'brief' => null,
    ]);

    expect($runWithDescription->formattedPrompt())->toBe("Export CSV\n\nStream rows cleanly.")
        ->and($runWithoutDescription->formattedPrompt())->toBe('Title only task');
});

it('appends the fixed step status block instructions to formattedPrompt for non-ACP-plan agents when the task has steps', function (AgentKind $agent) {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Ship plan sync',
        'description' => 'Keep checklist updated.',
    ]);

    TaskStep::factory()->for($task)->create(['title' => 'Inspect parser', 'position' => 0]);
    TaskStep::factory()->for($task)->create(['title' => 'Add validation', 'position' => 1]);

    $run = AgentRun::factory()->for($user)->for($project)->for($task)->create([
        'agent' => $agent,
        'brief' => [
            'content' => 'Confirmed brief body.',
        ],
    ]);

    $prompt = $run->formattedPrompt();

    expect($prompt)->toStartWith('Confirmed brief body.')
        ->and($prompt)->toContain('Inspect parser')
        ->and($prompt)->toContain('Add validation')
        ->and($prompt)->toContain('```keystone-plan')
        ->and($prompt)->toContain('"steps"')
        ->and($run->toCompanionRunArray()['prompt'])->toBe($prompt);
})->with([
    'antigravity' => [AgentKind::Antigravity],
    'claude-code' => [AgentKind::ClaudeCode],
]);

it('does not append step status block instructions for ACP-plan agents even when the task has steps', function (AgentKind $agent) {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Ship plan sync',
        'description' => 'Keep checklist updated.',
    ]);

    TaskStep::factory()->for($task)->create(['title' => 'Inspect parser', 'position' => 0]);

    $run = AgentRun::factory()->for($user)->for($project)->for($task)->create([
        'agent' => $agent,
        'brief' => [
            'content' => 'Confirmed brief body.',
        ],
    ]);

    expect($run->formattedPrompt())->toBe('Confirmed brief body.')
        ->and($run->toCompanionRunArray()['prompt'])->toBe('Confirmed brief body.');
})->with([
    'opencode' => [AgentKind::OpenCode],
    'codex' => [AgentKind::Codex],
]);

it('appends step status block instructions to task title and description when there is no brief snapshot', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Export CSV',
        'description' => 'Stream rows cleanly.',
    ]);

    TaskStep::factory()->for($task)->create(['title' => 'Add endpoint', 'position' => 0]);

    $run = AgentRun::factory()->for($user)->for($project)->for($task)->create([
        'agent' => AgentKind::Antigravity,
        'brief' => null,
    ]);

    $prompt = $run->formattedPrompt();

    expect($prompt)->toStartWith("Export CSV\n\nStream rows cleanly.")
        ->and($prompt)->toContain('1. Add endpoint')
        ->and($prompt)->toContain('```keystone-plan');
});
