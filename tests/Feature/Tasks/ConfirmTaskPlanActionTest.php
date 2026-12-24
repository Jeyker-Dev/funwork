<?php

use App\Actions\AiConversations\ApplyAskPlanBlockAction;
use App\Actions\Tasks\ConfirmTaskPlanAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Exceptions\Tasks\EmptyTaskPlanException;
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
