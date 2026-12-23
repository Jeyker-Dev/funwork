<?php

use App\Actions\AiConversations\ConfirmAskPlanChangeAction;
use App\Actions\AiConversations\DismissAskPlanChangeAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\AiConversations\UndoAskPlanChangesAction;
use App\Actions\Companion\FinishCompanionAskAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Data\AiProviders\AiReply;
use App\Data\Companion\FinishCompanionAskData;
use App\Enums\AgentKind;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\TaskStepStatus;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use App\Services\AiProviders\FakeAiProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function makeAskPlanContext(bool $withTask = true, bool $useDevice = true): array
{
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create(['name' => 'Keystone']);
    $task = $withTask
        ? Task::factory()->for($project)->create([
            'title' => 'Implement live plan updates',
            'description' => 'Update steps from Ask keystone-plan blocks.',
        ])
        : null;

    $device = null;
    $connection = null;

    if ($useDevice) {
        $device = CompanionDevice::factory()
            ->for($owner)
            ->create([
                'name' => 'Dev-Laptop',
                'last_seen_at' => now(),
                'linked_project_ids' => [$project->id],
                'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
            ]);
    } else {
        $connection = AiConnection::factory()->openRouter()->default()->create(['user_id' => $owner->id]);
    }

    $conversation = app(StartAiConversationAction::class)(
        $owner,
        $project,
        $useDevice ? $device : $connection,
        task: $task,
    );

    return [$owner, $project, $task, $conversation, $device, $connection];
}

function finishCompanionAskWithText(CompanionDevice $device, AiMessage $assistantMessage, string $content): AiMessage
{
    $assistantMessage->update(['content' => $content]);

    return app(FinishCompanionAskAction::class)(
        $device,
        $assistantMessage->id,
        new FinishCompanionAskData(
            status: AiMessageStatus::Completed,
            modelUsed: 'Gemini 2.5 Pro',
        ),
    );
}

it('applies a valid keystone-plan block from a companion Ask reply in the same turn and marks changed steps in the UI', function () {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();

    $existingToUpdate = TaskStep::factory()->for($task)->create(['title' => 'Write tests', 'position' => 0]);
    $unchangedStep = TaskStep::factory()->for($task)->running()->create(['title' => 'Check docs', 'position' => 1]);
    $untouchedStep = TaskStep::factory()->for($task)->create(['title' => 'Final review', 'position' => 2]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Let us start writing tests and add an edge-case check.');

    $replyText = <<<'MARKDOWN'
    Agreed, we will start writing tests and add an edge-case step.

    ```keystone-plan
    {
      "steps": [
        {"title": "  write tests ", "status": "in_progress"},
        {"title": "Check docs", "status": "in_progress"},
        {"title": "Add edge-case check", "status": "pending"},
        {"title": "Mark ready", "status": "completed"}
      ]
    }
    ```
    MARKDOWN;

    $finished = finishCompanionAskWithText($device, $pending, $replyText);

    expect($finished->status)->toBe(AiMessageStatus::Completed)
        ->and($finished->plan_warning)->toBeNull();

    $steps = $task->steps()->get();

    expect($steps)->toHaveCount(5)
        ->and($existingToUpdate->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($existingToUpdate->fresh()->completed_by_run_id)->toBeNull()
        ->and($unchangedStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($untouchedStep->fresh()->status)->toBe(TaskStepStatus::Pending);

    $addedEdgeCase = $steps->firstWhere('title', 'Add edge-case check');
    $addedMarkReady = $steps->firstWhere('title', 'Mark ready');

    expect($addedEdgeCase)->not->toBeNull()
        ->and($addedEdgeCase->status)->toBe(TaskStepStatus::Pending)
        ->and($addedEdgeCase->position)->toBe(3)
        ->and($addedEdgeCase->completed_by_run_id)->toBeNull()
        ->and($addedMarkReady)->not->toBeNull()
        ->and($addedMarkReady->status)->toBe(TaskStepStatus::Done)
        ->and($addedMarkReady->position)->toBe(4)
        ->and($addedMarkReady->completed_by_run_id)->toBeNull();

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation]);

    $component
        ->assertSeeHtml('data-test="ask-task-plan-card"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$existingToUpdate->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$addedEdgeCase->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$addedMarkReady->id.'"')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$unchangedStep->id.'"')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$untouchedStep->id.'"')
        ->assertSeeHtml('data-test="ask-plan-applied-'.$finished->id.'"')
        ->assertSeeHtml('data-test="undo-ask-plan-'.$finished->id.'"')
        ->assertSee('Changed')
        ->assertSee('Undo');
});

it('applies a valid keystone-plan block when an HTTP Ask reply job completes', function () {
    [$owner, $project, $task, $conversation] = makeAskPlanContext(withTask: true, useDevice: false);

    $step = TaskStep::factory()->for($task)->create(['title' => 'Design schema', 'position' => 0]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Let us mark schema design in progress and add migration step.',
    ]);

    $assistantMessage = AiMessage::factory()->pending()->create([
        'ai_conversation_id' => $conversation->id,
    ]);

    $replyText = <<<'MARKDOWN'
    Updated the plan.

    ```keystone-plan
    {"steps":[{"title":"Design schema","status":"in_progress"},{"title":"Create migration","status":"pending"}]}
    ```
    MARKDOWN;

    FakeAiProvider::fake([
        new AiReply($replyText, 'deepseek/deepseek-r1:free'),
    ]);

    GenerateAiReplyJob::dispatchSync($assistantMessage);

    $freshMessage = $assistantMessage->fresh();
    $createdStep = $task->steps()->where('title', 'Create migration')->first();

    expect($freshMessage->status)->toBe(AiMessageStatus::Completed)
        ->and($freshMessage->plan_warning)->toBeNull()
        ->and($step->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($createdStep)->not->toBeNull();

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-step-changed-'.$step->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$createdStep->id.'"')
        ->assertSeeHtml('data-test="undo-ask-plan-'.$freshMessage->id.'"');
});

it('does nothing and sets no warning for normal Ask replies without a keystone-plan block', function () {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();
    $step = TaskStep::factory()->for($task)->create(['title' => 'Existing step', 'position' => 0]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Just explain the approach.');
    $finished = finishCompanionAskWithText($device, $pending, 'Here is a normal reply mentioning `keystone-plan` inline only.');

    expect($finished->status)->toBe(AiMessageStatus::Completed)
        ->and($finished->plan_warning)->toBeNull()
        ->and($finished->plan_changes)->toBeNull()
        ->and($step->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($task->steps()->count())->toBe(1);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml('data-test="ask-plan-warning-'.$finished->id.'"')
        ->assertDontSeeHtml('data-test="ask-plan-applied-'.$finished->id.'"')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$step->id.'"');
});

it('does not modify any steps, shows a short error, and keeps the conversation working when the keystone-plan block is malformed', function (string $invalidReply) {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();

    $firstStep = TaskStep::factory()->for($task)->create(['title' => 'First step', 'position' => 0]);
    $secondStep = TaskStep::factory()->for($task)->running()->create(['title' => 'Second step', 'position' => 1]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Update the plan.');
    $finished = finishCompanionAskWithText($device, $pending, $invalidReply);

    expect($finished->status)->toBe(AiMessageStatus::Completed)
        ->and($finished->plan_warning)->not->toBeNull()
        ->and(mb_strlen((string) $finished->plan_warning))->toBeLessThanOrEqual(AiMessage::MAX_PLAN_WARNING_LENGTH)
        ->and($finished->plan_changes)->toBeNull()
        ->and($task->steps()->count())->toBe(2)
        ->and($firstStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($secondStep->fresh()->status)->toBe(TaskStepStatus::Running);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-plan-warning-'.$finished->id.'"')
        ->assertSee((string) $finished->plan_warning)
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$firstStep->id.'"')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$secondStep->id.'"')
        ->set('draft', 'Thanks, please retry with a valid block.')
        ->call('sendMessage')
        ->assertHasNoErrors();

    expect($conversation->messages()->where('role', AiMessageRole::User->value)->count())->toBe(2);
})->with([
    'unclosed fence' => ["Updated.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"}]}"],
    'trailing prose after block' => ["Updated.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"}]}\n```\n\nExtra text."],
    'malformed json' => ["Updated.\n\n```keystone-plan\n{not-json}\n```"],
    'empty steps list' => ["Updated.\n\n```keystone-plan\n{\"steps\":[]}\n```"],
    'invalid status mixed with valid entry' => ["Updated.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"},{\"title\":\"New step\",\"status\":\"done\"}]}\n```"],
    'empty title mixed with valid entry' => ["Updated.\n\n```keystone-plan\n{\"steps\":[{\"title\":\"First step\",\"status\":\"completed\"},{\"title\":\"   \",\"status\":\"in_progress\"}]}\n```"],
]);

it('protects steps already marked done by a run until the user explicitly confirms, while still applying non-protected changes', function () {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();
    $run = app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);

    $doneByRun = TaskStep::factory()->for($task)->done($run)->create(['title' => 'Audit auth', 'position' => 0]);
    $doneByRunSameStatus = TaskStep::factory()->for($task)->done($run)->create(['title' => 'Verify routes', 'position' => 1]);
    $doneManually = TaskStep::factory()->for($task)->done()->create(['title' => 'Manual step', 'position' => 2]);
    $openStep = TaskStep::factory()->for($task)->create(['title' => 'Write tests', 'position' => 3]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Reopen audit auth and start writing tests.');

    $replyText = <<<'MARKDOWN'
    Updated the plan based on the new scope.

    ```keystone-plan
    {
      "steps": [
        {"title": "Audit auth", "status": "pending"},
        {"title": "Verify routes", "status": "completed"},
        {"title": "Manual step", "status": "in_progress"},
        {"title": "Write tests", "status": "in_progress"}
      ]
    }
    ```
    MARKDOWN;

    $finished = finishCompanionAskWithText($device, $pending, $replyText);

    // Step done by a run is protected; unchanged run-done step is ignored; manual done and open step update normally.
    expect($doneByRun->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($doneByRun->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($doneByRunSameStatus->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($doneByRunSameStatus->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($doneManually->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($openStep->fresh()->status)->toBe(TaskStepStatus::Running)
        ->and($finished->pendingPlanConfirmations())->toHaveCount(1)
        ->and($finished->pendingPlanConfirmations()[0]['step_id'])->toBe($doneByRun->id);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-plan-confirmation-'.$finished->id.'"')
        ->assertSeeHtml('data-test="confirm-plan-step-'.$finished->id.'-'.$doneByRun->id.'"')
        ->assertSeeHtml('data-test="dismiss-plan-step-'.$finished->id.'-'.$doneByRun->id.'"')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$doneByRun->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$doneManually->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$openStep->id.'"');

    // Explicit user confirmation applies the change to the run-completed step and keeps it undoable.
    $component
        ->call('confirmPlanStepChange', $finished->id, $doneByRun->id)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="ask-plan-confirmation-'.$finished->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$doneByRun->id.'"');

    expect($doneByRun->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($doneByRun->fresh()->completed_by_run_id)->toBeNull();

    // Undoing restores the protected step back to Done with its original completed_by_run_id.
    $component
        ->call('undoPlanChanges', $finished->id)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$doneByRun->id.'"');

    expect($doneByRun->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($doneByRun->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($doneManually->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($openStep->fresh()->status)->toBe(TaskStepStatus::Pending);
});

it('lets the user dismiss a proposed change to a run-completed step without changing it', function () {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();
    $run = app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);
    $doneByRun = TaskStep::factory()->for($task)->done($run)->create(['title' => 'Locked step', 'position' => 0]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Reopen locked step.');
    $replyText = "```keystone-plan\n{\"steps\":[{\"title\":\"Locked step\",\"status\":\"pending\"}]}\n```";
    $finished = finishCompanionAskWithText($device, $pending, $replyText);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-plan-confirmation-'.$finished->id.'"')
        ->call('dismissPlanStepChange', $finished->id, $doneByRun->id)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="ask-plan-confirmation-'.$finished->id.'"')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$doneByRun->id.'"');

    expect($doneByRun->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($doneByRun->fresh()->completed_by_run_id)->toBe($run->id)
        ->and($finished->fresh()->pendingPlanConfirmations())->toBe([]);
});

it('undoes both updated and newly created steps and is idempotent on repeat calls', function () {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();
    $updatedStep = TaskStep::factory()->for($task)->create(['title' => 'Build UI', 'position' => 0]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Start UI and add a11y pass.');
    $replyText = <<<'MARKDOWN'
    Updated.

    ```keystone-plan
    {"steps":[{"title":"Build UI","status":"in_progress"},{"title":"Run a11y pass","status":"pending"}]}
    ```
    MARKDOWN;

    $finished = finishCompanionAskWithText($device, $pending, $replyText);
    $createdStep = $task->steps()->where('title', 'Run a11y pass')->firstOrFail();

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-step-changed-'.$updatedStep->id.'"')
        ->assertSeeHtml('data-test="ask-step-changed-'.$createdStep->id.'"')
        ->call('undoPlanChanges', $finished->id)
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="ask-plan-undone-'.$finished->id.'"')
        ->assertSee('Plan changes undone.')
        ->assertDontSeeHtml('data-test="ask-step-changed-'.$updatedStep->id.'"')
        ->assertDontSeeHtml('data-test="undo-ask-plan-'.$finished->id.'"');

    expect($updatedStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($task->steps()->whereKey($createdStep->id)->exists())->toBeFalse()
        ->and($task->steps()->count())->toBe(1)
        ->and($finished->fresh()->isPlanChangeUndone())->toBeTrue();

    // Repeating undo is a safe no-op.
    $component->call('undoPlanChanges', $finished->id)->assertHasNoErrors();

    expect($updatedStep->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($task->steps()->count())->toBe(1);
});

it('ignores keystone-plan blocks on conversations without a linked task', function () {
    Queue::fake();

    [$owner, , , $conversation, $device] = makeAskPlanContext(withTask: false);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Show me an example block.');
    $finished = finishCompanionAskWithText($device, $pending, "Example:\n\n```keystone-plan\n{bad json}\n```");

    expect($finished->status)->toBe(AiMessageStatus::Completed)
        ->and($finished->plan_warning)->toBeNull()
        ->and($finished->plan_changes)->toBeNull();
});

it('forbids unauthorized users from undoing or confirming Ask plan changes', function () {
    Queue::fake();

    [$owner, $project, $task, $conversation, $device] = makeAskPlanContext();
    $stranger = User::factory()->create();
    $run = app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);

    $doneByRun = TaskStep::factory()->for($task)->done($run)->create(['title' => 'Protected step', 'position' => 0]);
    $openStep = TaskStep::factory()->for($task)->create(['title' => 'Open step', 'position' => 1]);

    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Update both steps.');
    $replyText = <<<'MARKDOWN'
    ```keystone-plan
    {"steps":[{"title":"Protected step","status":"pending"},{"title":"Open step","status":"in_progress"}]}
    ```
    MARKDOWN;

    $finished = finishCompanionAskWithText($device, $pending, $replyText);

    expect(fn () => app(UndoAskPlanChangesAction::class)($finished, $stranger))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(ConfirmAskPlanChangeAction::class)($finished, $stranger, $doneByRun->id))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(DismissAskPlanChangeAction::class)($finished, $stranger, $doneByRun->id))
        ->toThrow(AuthorizationException::class);

    expect($doneByRun->fresh()->status)->toBe(TaskStepStatus::Done)
        ->and($openStep->fresh()->status)->toBe(TaskStepStatus::Running);
});
