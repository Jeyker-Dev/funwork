<?php

use App\Enums\CompanionAgentCli;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Livewire\Livewire;

it('shows the task steps and extra plan items on the agent run page', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Build Plan Sync']);
    $device = CompanionDevice::factory()->for($user)->create([
        'name' => 'thinkpad-workstation',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create([
        'plan_extras' => [
            ['content' => 'Clean up temporary fixture', 'priority' => 'low', 'status' => 'in_progress'],
        ],
    ]);

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'plan',
        'payload' => [
            'entries' => [
                ['content' => 'Clean up temporary fixture', 'priority' => 'low', 'status' => 'in_progress'],
            ],
        ],
    ]);

    TaskStep::factory()->for($task)->done($run)->create(['title' => 'Add migration', 'position' => 0]);
    TaskStep::factory()->for($task)->running()->create(['title' => 'Wire presenter', 'position' => 1]);
    TaskStep::factory()->for($task)->create(['title' => 'Verify UI', 'position' => 2]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('Waiting for agent activity…')
        ->assertSee('Plan')
        ->assertSeeInOrder([
            'Add migration',
            'Done',
            'Wire presenter',
            'Running',
            'Verify UI',
            'Pending',
        ])
        ->assertSee('Clean up temporary fixture')
        ->assertSee('Extra');
});

it('shows an empty plan state when the task has no steps and the run has no extras', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('Plan')
        ->assertSee('No steps for this task yet.')
        ->assertDontSeeHtml('data-test="run-plan-warning"');
});

it('displays a visible warning notice in the plan card when plan_warning is present', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    TaskStep::factory()->for($task)->create(['title' => 'Verify block parsing', 'position' => 0]);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->completed()->create([
        'plan_warning' => 'Plan steps were not updated: no step status block was found in the final response.',
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="run-plan-warning"')
        ->assertSee('Plan steps were not updated: no step status block was found in the final response.');
});
