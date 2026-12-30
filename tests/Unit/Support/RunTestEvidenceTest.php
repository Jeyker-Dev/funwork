<?php

use App\Support\RunTestEvidence;

it('reports no evidence when the run ran no test command', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'ls', 'statusKey' => 'completed'],
    ]);

    expect($evidence->status())->toBe('none')
        ->and($evidence->command())->toBeNull();
});

it('reports passed when a test command completed', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'php artisan test --compact', 'statusKey' => 'completed'],
    ]);

    expect($evidence->status())->toBe('passed')
        ->and($evidence->command())->toBe('php artisan test --compact');
});

it('reports failed when a test command failed', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => './vendor/bin/pest', 'statusKey' => 'failed'],
    ]);

    expect($evidence->status())->toBe('failed');
});

it('reports pending while the last test command is still running', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'composer test', 'statusKey' => 'in_progress'],
    ]);

    expect($evidence->status())->toBe('pending');
});

it('uses the most recent test command', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'php artisan test', 'statusKey' => 'failed'],
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'php artisan test --filter=Fixed', 'statusKey' => 'completed'],
    ]);

    expect($evidence->status())->toBe('passed')
        ->and($evidence->command())->toBe('php artisan test --filter=Fixed');
});

it('ignores non-execute tool calls even when their title mentions tests', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'read', 'title' => 'Read tests/Feature/PestHelpers.php', 'statusKey' => 'completed'],
    ]);

    expect($evidence->status())->toBe('none');
});

it('reads the Pest summary line from the latest test command output', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'php artisan test', 'statusKey' => 'completed', 'outputText' => "Tests:    1 failed, 2 passed (3 assertions)\nDuration: 1s"],
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'php artisan test --filter=X', 'statusKey' => 'completed', 'outputText' => 'Tests:    4 passed (9 assertions)'],
    ]);

    expect($evidence->summary())->toBe('4 passed')
        ->and($evidence->status())->toBe('passed');
});

it('has no summary when the output has no Pest summary line', function () {
    $evidence = RunTestEvidence::fromTimeline([
        ['type' => 'tool_call', 'kind' => 'execute', 'title' => 'composer test', 'statusKey' => 'failed', 'outputText' => 'Segmentation fault'],
    ]);

    expect($evidence->summary())->toBeNull()
        ->and($evidence->status())->toBe('failed');
});
