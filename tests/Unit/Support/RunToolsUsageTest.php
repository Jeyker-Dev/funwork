<?php

use App\Support\RunToolsUsage;

it('groups a run timeline into files, skills, MCP calls and commands', function () {
    $usage = RunToolsUsage::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'read', 'title' => 'Read README', 'statusKey' => 'completed', 'filePath' => 'README.md'],
        ['type' => 'tool_call', 'kind' => 'read', 'title' => 'Read skill', 'statusKey' => 'completed', 'filePath' => '.agents/skills/pest-testing/SKILL.md'],
        ['type' => 'tool_call', 'kind' => 'mcp', 'title' => 'get_task', 'statusKey' => 'completed', 'filePath' => null],
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'php artisan test', 'statusKey' => 'failed', 'filePath' => null],
    ]);

    $grouped = $usage->groupedToolsUsed();

    expect($grouped['files'])->toBe(['README.md', '.agents/skills/pest-testing/SKILL.md'])
        ->and($grouped['skills'])->toBe(['pest-testing'])
        ->and($grouped['mcp_calls'])->toBe([['server' => 'MCP', 'tool' => 'get_task', 'outcome' => 'allowed']])
        ->and($grouped['commands'])->toBe([['text' => 'php artisan test', 'outcome' => 'failed']])
        ->and($usage->hasRichToolsUsed())->toBeTrue();
});

it('reports no rich tools when a run timeline has no tool calls', function () {
    $usage = RunToolsUsage::fromTimeline([
        ['type' => 'message', 'kind' => null, 'title' => null, 'statusKey' => null, 'filePath' => null],
    ]);

    expect($usage->hasRichToolsUsed())->toBeFalse()
        ->and($usage->groupedToolsUsed()['files'])->toBe([])
        ->and($usage->hasNoToolAccess())->toBeFalse();
});

it('maps an in-progress command to pending', function () {
    $usage = RunToolsUsage::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'composer lint', 'statusKey' => 'in_progress', 'filePath' => null],
    ]);

    expect($usage->groupedToolsUsed()['commands'])->toBe([['text' => 'composer lint', 'outcome' => 'pending']]);
});

it('adds a denied run permission as a command with outcome denied', function () {
    $usage = RunToolsUsage::fromTimeline(
        [],
        [['title' => 'rm -rf build', 'kind' => 'execute']],
    );

    expect($usage->groupedToolsUsed()['commands'])->toBe([['text' => 'rm -rf build', 'outcome' => 'denied']])
        ->and($usage->hasRichToolsUsed())->toBeTrue();
});

it('adds a denied MCP permission as an MCP call with outcome denied', function () {
    $usage = RunToolsUsage::fromTimeline(
        [],
        [['title' => 'delete_task', 'kind' => 'mcp']],
    );

    expect($usage->groupedToolsUsed()['mcp_calls'])->toBe([['server' => 'MCP', 'tool' => 'delete_task', 'outcome' => 'denied']]);
});

it('shows a denied call once when its tool_call already reports it as failed', function () {
    $usage = RunToolsUsage::fromTimeline(
        [['type' => 'tool_call', 'kind' => 'execute', 'title' => 'ls', 'statusKey' => 'failed', 'filePath' => null]],
        [['title' => 'ls', 'kind' => 'execute']],
    );

    expect($usage->groupedToolsUsed()['commands'])->toBe([['text' => 'ls', 'outcome' => 'failed']]);
});
