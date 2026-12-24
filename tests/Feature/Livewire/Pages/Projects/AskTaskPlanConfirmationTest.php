<?php

use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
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
