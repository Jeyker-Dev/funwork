<?php

use App\Actions\AiConversations\ApplyAskPlanBlockAction;
use App\Actions\Tasks\AcknowledgeTaskPlanRiskAction;
use App\Actions\Tasks\ConfirmTaskPlanAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\PlanRiskCategory;
use App\Exceptions\Tasks\EmptyTaskPlanException;
use App\Exceptions\Tasks\PlanRiskNotAcknowledgedException;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

it('confirms the plan of a task that has steps', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();
    TaskStep::factory()->for($task)->create(['title' => 'Write migration']);

    app(ConfirmTaskPlanAction::class)($task, $user);

    expect($task->fresh()->plan_confirmed_at)->not->toBeNull();
});

it('rejects confirming a plan for a task with no steps', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();

    expect(fn () => app(ConfirmTaskPlanAction::class)($task, $user))
        ->toThrow(EmptyTaskPlanException::class);

    expect($task->fresh()->plan_confirmed_at)->toBeNull();
});

it('does not let another user confirm the plan', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();
    TaskStep::factory()->for($task)->create();

    expect(fn () => app(ConfirmTaskPlanAction::class)($task, $otherUser))
        ->toThrow(AuthorizationException::class);

    expect($task->fresh()->plan_confirmed_at)->toBeNull();
});

it('clears the confirmation when the plan changes', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();
    TaskStep::factory()->for($task)->create();
    app(ConfirmTaskPlanAction::class)($task, $user);

    $task->invalidatePlanConfirmation();

    expect($task->fresh()->plan_confirmed_at)->toBeNull()
        ->and($task->fresh()->hasConfirmedPlan())->toBeFalse();
});

it('clears the confirmation when the chat applies a plan block change', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();
    TaskStep::factory()->for($task)->create(['title' => 'Write migration']);
    app(ConfirmTaskPlanAction::class)($task, $user);

    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $message = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => "Adding a step.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Write Pest specs\",\"status\":\"pending\"}]}\n```",
    ]);

    app(ApplyAskPlanBlockAction::class)($message);

    expect($task->fresh()->hasConfirmedPlan())->toBeFalse();
});

function taskWithOneStep(User $user): Task
{
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->planNotConfirmed()->create();
    TaskStep::factory()->for($task)->create();

    return $task;
}

it('confirms a small task with no acknowledgement step', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);

    app(ConfirmTaskPlanAction::class)($task, $user);

    $task = $task->fresh();
    expect($task->hasConfirmedPlan())->toBeTrue()
        ->and($task->plan_risk_category)->toBe(PlanRiskCategory::None)
        ->and($task->plan_risk_acknowledged_at)->toBeNull();
});

it('does not confirm a flagged plan without acknowledgement', function (PlanRiskCategory $category) {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);

    expect(fn () => app(ConfirmTaskPlanAction::class)($task, $user, $category))
        ->toThrow(PlanRiskNotAcknowledgedException::class);

    $task = $task->fresh();
    expect($task->hasConfirmedPlan())->toBeFalse()
        ->and($task->plan_risk_acknowledged_at)->toBeNull();
})->with(array_filter(PlanRiskCategory::cases(), fn (PlanRiskCategory $category) => $category->requiresAcknowledgement()));

it('confirms a flagged plan once the risk is acknowledged and stores the category', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);

    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::Security);
    app(ConfirmTaskPlanAction::class)($task, $user, PlanRiskCategory::Security);

    $task = $task->fresh();
    expect($task->hasConfirmedPlan())->toBeTrue()
        ->and($task->plan_risk_category)->toBe(PlanRiskCategory::Security)
        ->and($task->plan_risk_acknowledged_at)->not->toBeNull();
});

it('confirms a flagged plan that still has open questions in the chat', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Open question: should the export include archived rows?',
    ]);

    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::Data);
    app(ConfirmTaskPlanAction::class)($task, $user, PlanRiskCategory::Data);

    expect($task->fresh()->hasConfirmedPlan())->toBeTrue();
});

it('clears the acknowledgement when the plan changes after it', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);
    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::Concurrency);
    app(ConfirmTaskPlanAction::class)($task, $user, PlanRiskCategory::Concurrency);

    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $message = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => "Adding a step.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Lock the row\",\"status\":\"pending\"}]}\n```",
    ]);

    app(ApplyAskPlanBlockAction::class)($message);

    $task = $task->fresh();
    expect($task->hasConfirmedPlan())->toBeFalse()
        ->and($task->plan_risk_acknowledged_at)->toBeNull();
});

it('keeps a plan confirmed before the risk rule confirmed', function () {
    $task = Task::factory()->create(['plan_confirmed_at' => now()->subWeek()]);

    $task = $task->fresh();
    expect($task->hasConfirmedPlan())->toBeTrue()
        ->and($task->plan_risk_category)->toBeNull()
        ->and($task->plan_risk_acknowledged_at)->toBeNull();
});

it('stores the category and the time when the risk is acknowledged', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);

    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::Data);

    expect($task->plan_risk_category)->toBe(PlanRiskCategory::Data)
        ->and($task->plan_risk_acknowledged_at)->not->toBeNull()
        ->and($task->hasConfirmedPlan())->toBeFalse();
});

it('does not confirm a flagged plan acknowledged for another category', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);
    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::Data);

    expect(fn () => app(ConfirmTaskPlanAction::class)($task, $user, PlanRiskCategory::Security))
        ->toThrow(PlanRiskNotAcknowledgedException::class);

    expect($task->fresh()->hasConfirmedPlan())->toBeFalse();
});

it('does not store an acknowledgement for a small task', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);

    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::None);

    expect($task->plan_risk_acknowledged_at)->toBeNull();
});

it('clears an acknowledgement when the plan changes before it is confirmed', function () {
    $user = User::factory()->create();
    $task = taskWithOneStep($user);
    $task = app(AcknowledgeTaskPlanRiskAction::class)($task, $user, PlanRiskCategory::Concurrency);

    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $message = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => "Adding a step.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"Lock the row\",\"status\":\"pending\"}]}\n```",
    ]);

    app(ApplyAskPlanBlockAction::class)($message);

    expect($task->fresh()->plan_risk_acknowledged_at)->toBeNull();
});
