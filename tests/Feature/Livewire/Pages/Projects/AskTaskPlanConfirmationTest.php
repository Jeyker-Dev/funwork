<?php

use App\Enums\AgentKind;
use App\Enums\CompanionAgentCli;
use App\Models\AgentRun;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function askPlanFixture(bool $planConfirmed, bool $withSteps): array
{
    $owner = User::factory()->create();
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->for($project)->create();
    if ($planConfirmed) {
        $task->confirmPlan();
    } else {
        $task->invalidatePlanConfirmation();
    }
    if ($withSteps) {
        TaskStep::factory()->for($task)->create(['title' => 'Write Pest specs', 'position' => 0]);
    }
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $owner->id]);

    return [$owner, $project, $task, $conversation];
}

it('shows the confirm plan button when the plan has steps and is not confirmed', function () {
    [$owner, $project, , $conversation] = askPlanFixture(planConfirmed: false, withSteps: true);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->assertSeeHtml('data-test="ask-confirm-plan"')
        ->assertDontSeeHtml('data-test="ask-start-run"');
});

it('confirming the plan from ask shows the start run control and hides confirm', function () {
    [$owner, $project, $task, $conversation] = askPlanFixture(planConfirmed: false, withSteps: true);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->call('confirmTaskPlan')
        ->assertSeeHtml('data-test="ask-start-run"')
        ->assertDontSeeHtml('data-test="ask-confirm-plan"');

    expect($task->fresh()->hasConfirmedPlan())->toBeTrue();
});

it('shows an error and keeps the plan unconfirmed when the task has no steps', function () {
    [$owner, $project, $task, $conversation] = askPlanFixture(planConfirmed: false, withSteps: false);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->call('confirmTaskPlan')
        ->assertHasErrors(['plan']);

    expect($task->fresh()->hasConfirmedPlan())->toBeFalse();
});

it('does not render the brief card or enqueue brief draft jobs from ask', function () {
    Queue::fake();

    [$owner, $project, , $conversation] = askPlanFixture(planConfirmed: false, withSteps: true);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->assertDontSeeHtml('data-test="run-brief-card"')
        ->assertDontSee('Generate brief');

    Queue::assertNothingPushed();
});

it('mounts the run modal from a confirmed plan and starts a run with no brief snapshot', function () {
    [$owner, $project, $task, $conversation] = askPlanFixture(planConfirmed: false, withSteps: true);
    $task->update(['description' => 'Plan-driven task description.']);

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'ask-laptop',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->assertDontSeeLivewire('projects.tasks.run-with-agent-modal');

    $task->confirmPlan();

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->assertSeeHtml('data-test="ask-start-run"')
        ->assertSeeLivewire('projects.tasks.run-with-agent-modal');

    Livewire::actingAs($owner)
        ->test('projects.tasks.run-with-agent-modal', [
            'project' => $project,
            'task' => $task->fresh(),
            'conversationId' => $conversation->id,
        ])
        ->assertSee('Plan-driven task description.')
        ->assertDontSee('Confirmed brief')
        ->set('deviceId', $device->id)
        ->call('startRun')
        ->assertHasNoErrors();

    $run = AgentRun::query()->where('task_id', $task->id)->firstOrFail();

    expect($run->brief)->toBeNull()
        ->and($run->agent)->toBe(AgentKind::Antigravity)
        ->and($run->formattedPrompt())->toContain('Plan-driven task description.')
        ->and($run->formattedPrompt())->toContain('Write Pest specs')
        ->and($run->formattedPrompt())->toContain('```keystone-plan');
});
