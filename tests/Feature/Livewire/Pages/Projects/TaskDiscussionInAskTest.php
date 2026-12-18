<?php

use App\Actions\AiConversations\RenameAiConversationAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use App\Support\TaskDiscussionQuestions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('starting a conversation from a task sets the Task title truncated to TITLE_MAX_LENGTH and preserves it across the first user question', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $shortTask = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Implement Runs Brief Flow',
    ]);

    $longTask = Task::factory()->create([
        'project_id' => $project->id,
        'title' => str_repeat('Very long task title segment ', 5),
    ]);

    $shortConversation = app(StartAiConversationAction::class)($owner, $project, task: $shortTask);
    $longConversation = app(StartAiConversationAction::class)($owner, $project, task: $longTask);

    expect($shortConversation->title)->toBe('Task: Implement Runs Brief Flow')
        ->and($shortConversation->messages()->count())->toBe(0)
        ->and($longConversation->title)->toStartWith('Task: ')
        ->and(mb_strlen((string) $longConversation->title))->toBeLessThanOrEqual(AiConversation::TITLE_MAX_LENGTH);

    Queue::assertNothingPushed();

    // First user question does not overwrite the task title.
    $pendingReply = app(SendAiMessageAction::class)($shortConversation, $owner, 'What edge cases should we consider first?');

    expect($pendingReply->status)->toBe(AiMessageStatus::Pending)
        ->and($shortConversation->fresh()->title)->toBe('Task: Implement Runs Brief Flow');

    // Explicit user rename still works.
    app(RenameAiConversationAction::class)($shortConversation, $owner, 'Custom Brief Discussion');

    expect($shortConversation->fresh()->title)->toBe('Custom Brief Discussion');
});

test('ask page shows the linked task acceptance criteria and ordered steps above the messages without calling AI', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Harden Export Pipeline',
        'description' => "- [ ] Validate CSV headers before streaming\n- [ ] Handle empty exports cleanly",
    ]);

    TaskStep::factory()->done()->create([
        'task_id' => $task->id,
        'title' => 'Audit existing exporter',
        'position' => 1,
    ]);
    TaskStep::factory()->create([
        'task_id' => $task->id,
        'title' => 'Add streaming header validation',
        'position' => 2,
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, task: $task);

    // Visible when there are no messages yet.
    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-task-plan-card"')
        ->assertSee('Task plan')
        ->assertSee('Acceptance criteria')
        ->assertSee('Validate CSV headers before streaming')
        ->assertSee('Handle empty exports cleanly')
        ->assertSeeInOrder(['Audit existing exporter', 'Done', 'Add streaming header validation', 'Pending']);

    // Still visible above the messages once conversation has messages.
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Where should the header validation live?',
    ]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Put it in the export action.',
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-task-plan-card"')
        ->assertSeeInOrder([
            'Validate CSV headers before streaming',
            'Add streaming header validation',
            'Where should the header validation live?',
            'Put it in the export action.',
        ]);

    Queue::assertNothingPushed();
});

test('ask page shows empty states in the plan block when the linked task has no acceptance criteria or steps', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Explore caching options',
        'description' => null,
    ]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $owner->id,
        'ai_connection_id' => $connection->id,
        'title' => AiConversation::titleForTask($task),
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-task-plan-card"')
        ->assertSee('No acceptance criteria yet.')
        ->assertSee('No steps yet.');
});

test('linked task shows 2 or 3 clickable open questions only when there are no messages and never saves an assistant message upfront', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Refine Onboarding Checklist',
        'description' => "- [ ] Persist skipped steps per user\n- [ ] Keep mobile layout compact",
    ]);

    TaskStep::factory()->create([
        'task_id' => $task->id,
        'title' => 'Store skipped state in user preferences',
        'position' => 1,
    ]);
    TaskStep::factory()->create([
        'task_id' => $task->id,
        'title' => 'Update onboarding banner component',
        'position' => 2,
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, task: $task);
    $expectedQuestions = TaskDiscussionQuestions::forTask($task);

    expect($expectedQuestions)->toHaveCount(3)
        ->and($conversation->messages()->count())->toBe(0);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-task-opening"')
        ->assertSeeHtml('data-test="ask-example-0"')
        ->assertSeeHtml('data-test="ask-example-1"')
        ->assertSeeHtml('data-test="ask-example-2"')
        ->assertSee('Persist skipped steps per user')
        ->assertSee('Store skipped state in user preferences')
        ->assertDontSee('What tasks are open or blocked right now?');

    Queue::assertNothingPushed();
    expect($conversation->messages()->count())->toBe(0);

    // Clicking an open question sends it as a user message and hides the starter questions while keeping the plan block.
    $component->call('askExample', $expectedQuestions[0])
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="ask-task-opening"')
        ->assertDontSeeHtml('data-test="ask-example-0"')
        ->assertSeeHtml('data-test="ask-task-plan-card"')
        ->assertSee($expectedQuestions[0]);

    expect($conversation->fresh()->title)->toBe('Task: Refine Onboarding Checklist')
        ->and($conversation->messages()->where('role', AiMessageRole::User->value)->count())->toBe(1);

    Queue::assertPushed(GenerateAiReplyJob::class);
});

test('linked task discussion does not lock the user to starter questions and hides them when messages already exist', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Verify Webhook Retries',
        'description' => 'Ensure failed deliveries retry with exponential backoff.',
    ]);

    TaskStep::factory()->done()->create([
        'task_id' => $task->id,
        'title' => 'Configure retry middleware',
        'position' => 1,
    ]);

    expect(TaskDiscussionQuestions::forTask($task))->toHaveCount(2);

    $conversation = app(StartAiConversationAction::class)($owner, $project, task: $task);

    // User ignores starter questions and sends a free-form message directly.
    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-task-opening"')
        ->set('draft', 'Should we cap retries at 5 attempts?')
        ->call('sendMessage')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="ask-task-opening"')
        ->assertDontSeeHtml('data-test="ask-example-0"')
        ->assertSeeHtml('data-test="ask-task-plan-card"')
        ->assertSee('Should we cap retries at 5 attempts?');

    expect($conversation->fresh()->title)->toBe('Task: Verify Webhook Retries');
});
