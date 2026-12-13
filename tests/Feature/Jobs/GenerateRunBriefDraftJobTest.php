<?php

use App\Actions\RunBriefs\RequestRunBriefDraftAction;
use App\Data\AiProviders\AiReply;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\AiProvider;
use App\Enums\RunBriefStatus;
use App\Exceptions\AiConversations\MissingAiConnectionException;
use App\Exceptions\AiProviders\AiRateLimitedException;
use App\Jobs\GenerateRunBriefDraftJob;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use App\Services\AiProviders\FakeAiProvider;
use Illuminate\Support\Facades\Exceptions;

it('generates a draft brief from capped conversation history, task criteria, and steps with cited message IDs', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $connection = AiConnection::factory()->openRouter()->default()->create(['user_id' => $user->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'title' => 'Build Run Brief Flow',
        'description' => '- [ ] Generate brief with citations',
    ]);
    TaskStep::factory()->create([
        'task_id' => $task->id,
        'title' => 'Create run_briefs migration',
        'position' => 0,
    ]);

    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => $connection->id,
    ]);

    $chunkLength = intdiv(RequestRunBriefDraftAction::BRIEF_MAX_HISTORY_CHARS, 2) + 500;
    $oldestMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'OLDEST_BRIEF_MSG_'.str_repeat('x', $chunkLength),
    ]);
    $recentMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'RECENT_BRIEF_MSG_'.str_repeat('y', $chunkLength),
    ]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    $fake = FakeAiProvider::fake([
        new AiReply(
            json_encode([
                'content' => 'Build run_briefs schema and actions using the agreed pattern.',
                'sources' => [$recentMessage->id],
            ], JSON_THROW_ON_ERROR),
            'deepseek/deepseek-r1:free',
        ),
    ]);

    GenerateRunBriefDraftJob::dispatchSync($draft, $conversation, $task, RequestRunBriefDraftAction::BRIEF_MAX_HISTORY_CHARS);

    $fresh = $draft->fresh();
    $sentText = implode("\n", array_map(fn ($message): string => $message->content, $fake->lastMessages()));

    expect($fresh->status)->toBe(RunBriefStatus::Draft)
        ->and($fresh->content)->toBe('Build run_briefs schema and actions using the agreed pattern.')
        ->and($fresh->sources)->toBe([$recentMessage->id])
        ->and($fresh->error)->toBeNull()
        ->and($fake->callCount())->toBe(1)
        ->and($sentText)->toContain('Build Run Brief Flow')
        ->and($sentText)->toContain('Generate brief with citations')
        ->and($sentText)->toContain('Create run_briefs migration')
        ->and($sentText)->toContain($recentMessage->content)
        ->and($sentText)->not->toContain($oldestMessage->content);
});

it('marks the draft failed when a BusinessRuleException occurs without reporting', function () {
    Exceptions::fake();

    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $connection = AiConnection::factory()->openRouter()->default()->create([
        'user_id' => $user->id,
        'api_key' => 'sk-or-brief-secret-1111',
    ]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => $connection->id,
    ]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    FakeAiProvider::fake([
        AiRateLimitedException::forOpenRouterFree(),
    ]);

    GenerateRunBriefDraftJob::dispatchSync($draft, $conversation, $task);

    $fresh = $draft->fresh();

    expect($fresh->status)->toBe(RunBriefStatus::Failed)
        ->and($fresh->content)->toBe('')
        ->and($fresh->error)->toBe("You reached OpenRouter's usage limit. Try again later. It resets at midnight UTC.");

    Exceptions::assertNothingReported();
});

it('marks the draft failed and reports unexpected Throwables without leaking the API key', function () {
    Exceptions::fake();

    $secretKey = 'sk-ant-brief-leak-9999';
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $connection = AiConnection::factory()->default()->create([
        'user_id' => $user->id,
        'provider' => AiProvider::Anthropic,
        'api_key' => $secretKey,
    ]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => $connection->id,
    ]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    FakeAiProvider::fake([
        new RuntimeException("Crash with {$secretKey}"),
    ]);

    GenerateRunBriefDraftJob::dispatchSync($draft, $conversation, $task);

    $fresh = $draft->fresh();

    expect($fresh->status)->toBe(RunBriefStatus::Failed)
        ->and($fresh->content)->toBe('')
        ->and($fresh->error)->toBe('Something went wrong. Try again.')
        ->and($fresh->error)->not->toContain($secretKey);

    Exceptions::assertReported(function (RuntimeException $reported) use ($secretKey): bool {
        return ! str_contains($reported->getMessage(), $secretKey);
    });
});

it('marks the draft failed when no AI connection is available or when the worker fails', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => null,
    ]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    $fake = FakeAiProvider::fake();

    GenerateRunBriefDraftJob::dispatchSync($draft, $conversation, $task);

    expect($fake->callCount())->toBe(0)
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->error)->toBe(MissingAiConnectionException::make()->getMessage());

    $timedOutDraft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    (new GenerateRunBriefDraftJob($timedOutDraft))->failed(new RuntimeException('Timed out'));

    expect($timedOutDraft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($timedOutDraft->fresh()->error)->toBe('Something went wrong. Try again.');
});

it('marks the draft failed when the model returns empty content', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $connection = AiConnection::factory()->default()->create(['user_id' => $user->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $user->id,
        'ai_connection_id' => $connection->id,
    ]);
    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => '',
    ]);

    FakeAiProvider::fake([
        new AiReply(json_encode(['content' => '   ', 'sources' => []], JSON_THROW_ON_ERROR), 'gpt-5'),
    ]);

    GenerateRunBriefDraftJob::dispatchSync($draft, $conversation, $task);

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Failed)
        ->and($draft->fresh()->content)->toBe('')
        ->and($draft->fresh()->error)->toBe('Brief content cannot be empty.');
});
