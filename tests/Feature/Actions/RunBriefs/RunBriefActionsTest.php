<?php

use App\Actions\AiConversations\BuildAiChatMessagesAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\RunBriefs\CompleteRunBriefDraftAction;
use App\Actions\RunBriefs\ConfirmRunBriefAction;
use App\Actions\RunBriefs\EditRunBriefDraftAction;
use App\Actions\RunBriefs\RequestRunBriefDraftAction;
use App\Actions\RunBriefs\SnapshotRunBriefAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\RunBriefStatus;
use App\Enums\TaskStepStatus;
use App\Exceptions\RunBriefs\ConversationMissingTaskException;
use App\Exceptions\RunBriefs\EmptyRunBriefException;
use App\Exceptions\RunBriefs\InvalidRunBriefCitationException;
use App\Exceptions\RunBriefs\RunBriefAlreadyConfirmedException;
use App\Exceptions\RunBriefs\RunBriefNotConfirmedException;
use App\Jobs\GenerateAiReplyJob;
use App\Jobs\GenerateRunBriefDraftJob;
use App\Models\AgentRun;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use App\Services\AiProviders\FakeAiProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;

it('creates a draft row and dispatches the reply path without calling the model inline', function () {
    Queue::fake();
    $fakeProvider = FakeAiProvider::fake();

    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    AiConnection::factory()->default()->create(['user_id' => $user->id]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
    ]);

    $draft = app(RequestRunBriefDraftAction::class)($conversation, $user);

    expect($draft)->toBeInstanceOf(RunBrief::class)
        ->and($draft->ai_conversation_id)->toBe($conversation->id)
        ->and($draft->task_id)->toBe($task->id)
        ->and($draft->content)->toBe('')
        ->and($draft->status)->toBe(RunBriefStatus::Draft)
        ->and($draft->confirmed_at)->toBeNull()
        ->and($fakeProvider->callCount())->toBe(0);

    Queue::assertPushed(
        GenerateRunBriefDraftJob::class,
        fn (GenerateRunBriefDraftJob $job): bool => $job->runBrief->is($draft)
            && $job->conversation?->is($conversation)
            && $job->task?->is($task)
            && $job->historyCap === RequestRunBriefDraftAction::BRIEF_MAX_HISTORY_CHARS,
    );

    // Enforces at most one current draft per conversation while keeping confirmed versions.
    $confirmed = RunBrief::factory()->confirmed()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
    ]);

    $secondDraft = app(RequestRunBriefDraftAction::class)($conversation, $user);

    expect($conversation->runBriefs()->where('status', RunBriefStatus::Draft->value)->count())->toBe(1)
        ->and($conversation->runBriefs()->where('status', RunBriefStatus::Confirmed->value)->count())->toBe(1)
        ->and($confirmed->fresh()->status)->toBe(RunBriefStatus::Confirmed)
        ->and($secondDraft->id)->not->toBe($draft->id);
});

it('rejects requesting a draft when the conversation has no linked task', function () {
    Queue::fake();

    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $conversation = AiConversation::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'task_id' => null,
    ]);

    expect(fn () => app(RequestRunBriefDraftAction::class)($conversation, $user))
        ->toThrow(ConversationMissingTaskException::class);

    Queue::assertNothingPushed();
});

it('stores content and cited message sources when completing a draft', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);

    $firstMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
    ]);
    $secondMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
    ]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    $completed = app(CompleteRunBriefDraftAction::class)(
        $draft,
        '  Use Sanctum tokens and Pest feature tests.  ',
        [$firstMessage->id, $secondMessage->id, $firstMessage->id],
    );

    expect($completed->content)->toBe('Use Sanctum tokens and Pest feature tests.')
        ->and($completed->sources)->toBe([$firstMessage->id, $secondMessage->id])
        ->and($completed->status)->toBe(RunBriefStatus::Draft);
});

it('rejects citations to messages outside the conversation with a named exception', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $otherConversation = AiConversation::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
    ]);

    $ownMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
    ]);
    $foreignMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $otherConversation->id,
        'role' => AiMessageRole::Assistant,
    ]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    expect(fn () => app(CompleteRunBriefDraftAction::class)(
        $draft,
        'Draft referencing another chat.',
        [$ownMessage->id, $foreignMessage->id],
    ))->toThrow(InvalidRunBriefCitationException::class);

    expect($draft->fresh()->content)->toBe('')
        ->and($draft->fresh()->sources)->toBeNull();
});

it('rejects confirming an empty brief with EmptyRunBriefException', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '   ',
    ]);

    expect(fn () => app(ConfirmRunBriefAction::class)($draft, $user))
        ->toThrow(EmptyRunBriefException::class);

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Draft)
        ->and($draft->fresh()->confirmed_at)->toBeNull();
});

it('sets status confirmed and confirmed_at when confirming a non-empty draft', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Ready for execution.',
    ]);

    $confirmed = app(ConfirmRunBriefAction::class)($draft, $user);

    expect($confirmed->status)->toBe(RunBriefStatus::Confirmed)
        ->and($confirmed->confirmed_at)->not->toBeNull();
});

it('updates a draft when edited and rejects edits on a confirmed brief with RunBriefAlreadyConfirmedException', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Initial draft',
    ]);

    $updated = app(EditRunBriefDraftAction::class)($draft, $user, '  Updated draft content  ');

    expect($updated->content)->toBe('Updated draft content')
        ->and($updated->status)->toBe(RunBriefStatus::Draft);

    $confirmed = app(ConfirmRunBriefAction::class)($updated, $user);

    expect(fn () => app(EditRunBriefDraftAction::class)($confirmed, $user, 'Attempted mutation'))
        ->toThrow(RunBriefAlreadyConfirmedException::class);

    expect($confirmed->fresh()->content)->toBe('Updated draft content');
});

it('snapshots the confirmed brief, acceptance criteria, and steps without being affected by later task edits', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'description' => "- [ ] Keep criteria intact\n- [ ] Verify snapshot immutability",
    ]);

    $stepOne = TaskStep::factory()->create([
        'task_id' => $task->id,
        'title' => 'Create schema',
        'position' => 0,
        'status' => TaskStepStatus::Done,
    ]);
    $stepTwo = TaskStep::factory()->create([
        'task_id' => $task->id,
        'title' => 'Implement action',
        'position' => 1,
        'status' => TaskStepStatus::Pending,
    ]);

    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $message = AiMessage::factory()->create(['ai_conversation_id' => $conversation->id]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Execute schema and action with Pest coverage.',
        'sources' => [$message->id],
    ]);

    // Unconfirmed brief cannot be snapshotted for a run.
    $agentRun = AgentRun::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'task_id' => $task->id,
    ]);

    expect(fn () => app(SnapshotRunBriefAction::class)($agentRun, $draft))
        ->toThrow(RunBriefNotConfirmedException::class);

    $confirmed = app(ConfirmRunBriefAction::class)($draft, $user);

    $snapshottedRun = app(SnapshotRunBriefAction::class)($agentRun, $confirmed);

    expect($snapshottedRun->brief)->toMatchArray([
        'run_brief_id' => $confirmed->id,
        'ai_conversation_id' => $conversation->id,
        'content' => 'Execute schema and action with Pest coverage.',
        'sources' => [$message->id],
        'acceptance_criteria' => "- [ ] Keep criteria intact\n- [ ] Verify snapshot immutability",
        'steps' => [
            ['title' => 'Create schema', 'position' => 0, 'status' => 'done'],
            ['title' => 'Implement action', 'position' => 1, 'status' => 'pending'],
        ],
    ]);

    // Mutate task criteria and steps later; stored snapshot remains unchanged.
    $task->updateDescription('- [ ] Completely rewritten criteria');
    $stepOne->update(['title' => 'Renamed step', 'status' => TaskStepStatus::Pending]);
    $stepTwo->delete();
    TaskStep::factory()->create(['task_id' => $task->id, 'title' => 'Brand new step', 'position' => 2]);

    $persistedBrief = $agentRun->fresh()->brief;

    expect($persistedBrief['acceptance_criteria'])->toBe("- [ ] Keep criteria intact\n- [ ] Verify snapshot immutability")
        ->and($persistedBrief['steps'])->toBe([
            ['title' => 'Create schema', 'position' => 0, 'status' => 'done'],
            ['title' => 'Implement action', 'position' => 1, 'status' => 'pending'],
        ]);
});

it('forbids another user from requesting, editing, or confirming a brief via AiConversationPolicy', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $owner->id]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Owners draft',
    ]);

    expect(fn () => app(RequestRunBriefDraftAction::class)($conversation, $intruder))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(EditRunBriefDraftAction::class)($draft, $intruder, 'Intruder edit'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(ConfirmRunBriefAction::class)($draft, $intruder))
        ->toThrow(AuthorizationException::class);

    expect($draft->fresh()->content)->toBe('Owners draft')
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Draft);

    Queue::assertNothingPushed();
});

it('keeps Ask message sending and MAX_HISTORY_CHARS capping working as before', function () {
    Queue::fake();

    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    AiConnection::factory()->default()->create(['user_id' => $user->id]);
    $conversation = AiConversation::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
    ]);

    $chunkLength = intdiv(BuildAiChatMessagesAction::MAX_HISTORY_CHARS, 2) + 500;
    $oldest = 'OLDEST_ASK_'.str_repeat('a', $chunkLength);
    $recent = 'RECENT_ASK_'.str_repeat('b', $chunkLength);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => $oldest,
    ]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => $recent,
    ]);

    $pending = app(SendAiMessageAction::class)($conversation, $user, 'Latest Ask question');
    $currentQuestion = $conversation->messages()
        ->where('role', AiMessageRole::User->value)
        ->reorder('id', 'desc')
        ->firstOrFail();

    $chatMessages = app(BuildAiChatMessagesAction::class)($conversation, $currentQuestion);
    $contents = array_map(fn ($message): string => $message->content, $chatMessages);

    expect($pending->status)->toBe(AiMessageStatus::Pending)
        ->and(BuildAiChatMessagesAction::MAX_HISTORY_CHARS)->toBe(12_000)
        ->and($contents)->not->toContain($oldest)
        ->toContain($recent)
        ->and($chatMessages[array_key_last($chatMessages)]->content)->toBe('Latest Ask question');

    Queue::assertPushed(
        GenerateAiReplyJob::class,
        fn (GenerateAiReplyJob $job): bool => $job->assistantMessage->is($pending),
    );
});
