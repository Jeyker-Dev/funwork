<?php

use App\Enums\AgentPermissionStatus;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Livewire\Livewire;

it('shows the tools a run used, including MCP calls, skills and commands', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'read-1', 'kind' => 'read', 'title' => 'Read skill', 'status' => 'completed', 'locations' => [['path' => '.agents/skills/pest-testing/SKILL.md']]],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'mcp-1', 'kind' => 'mcp', 'title' => 'get_task', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 3,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-1', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed'],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="ask-tools-used"')
        ->assertSee('pest-testing')
        ->assertSee('get_task')
        ->assertSee('php artisan test');
});

it('does not show a tools section for a run with no tool calls', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertDontSeeHtml('data-test="ask-tools-used"');
});

it('shows a denied run permission as a denied command', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunPermission::factory()->for($run)->create([
        'title' => 'rm -rf build',
        'kind' => 'execute',
        'status' => AgentPermissionStatus::Denied,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="ask-tools-used"')
        ->assertSee('rm -rf build');
});

it('shows a run that only read a skill, with no commands or MCP calls', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'read-skill-1', 'kind' => 'read', 'title' => 'Read skill', 'status' => 'completed', 'locations' => [['path' => '.agents/skills/pest-testing/SKILL.md']]],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="ask-tools-used"')
        ->assertSee('pest-testing');
});

it('labels a denied command as failed when its resolved tool_call reports failed', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-denied-1', 'kind' => 'execute', 'title' => 'ls', 'status' => 'failed'],
    ]);
    AgentRunPermission::factory()->for($run)->create([
        'title' => 'ls',
        'kind' => 'execute',
        'status' => AgentPermissionStatus::Denied,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk();

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);
    $toolsBlock = $xpath->query('//*[@data-test="ask-tools-used"]')->item(0);

    expect($toolsBlock)->not->toBeNull()
        ->and($toolsBlock?->textContent)->toContain('Failed')
        ->and($toolsBlock?->textContent)->not->toContain('Denied');
});
