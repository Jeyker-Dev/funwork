<?php

use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Livewire\Livewire;

it('shows passed test evidence with the test command', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'test-1', 'kind' => 'execute', 'title' => 'php artisan test --compact', 'status' => 'completed'],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="run-test-evidence"')
        ->assertSee('Passed')
        ->assertSee('php artisan test --compact');
});

it('shows no test evidence when the run ran no test command', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="run-test-evidence"')
        ->assertSee('No test evidence');
});

it('shows the pass and fail counts from the test output', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'test-counts-1', 'kind' => 'execute', 'title' => 'php artisan test --compact', 'status' => 'in_progress'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'tool_call_update',
        'payload' => [
            'toolCallId' => 'test-counts-1',
            'kind' => 'execute',
            'title' => 'php artisan test --compact',
            'status' => 'failed',
            'content' => [['type' => 'content', 'content' => ['type' => 'text', 'text' => "   FAIL  Tests\\Feature\\Thing\n\n  Tests:    1 failed, 2 passed (3 assertions)\n  Duration: 1.20s"]]],
        ],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('1 failed, 2 passed');
});
