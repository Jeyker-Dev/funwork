<?php

use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentKind;
use App\Enums\CompanionAgentCli;
use App\Exceptions\Tasks\TaskPlanNotConfirmedException;
use App\Models\AgentRun;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

function runFixtureForPlanGate(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();
    TaskStep::factory()->for($task)->create();

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    return [$user, $task, $device];
}

it('rejects starting a run when the task plan is not confirmed', function () {
    [$user, $task, $device] = runFixtureForPlanGate();

    expect(fn () => app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity))
        ->toThrow(TaskPlanNotConfirmedException::class);

    expect(AgentRun::query()->count())->toBe(0);
});

it('starts a run when the task plan is confirmed', function () {
    [$user, $task, $device] = runFixtureForPlanGate();
    $task->confirmPlan();

    $run = app(StartAgentRunAction::class)($user, $task->fresh(), $device, AgentKind::Antigravity);

    expect($run->task_id)->toBe($task->id);
});
