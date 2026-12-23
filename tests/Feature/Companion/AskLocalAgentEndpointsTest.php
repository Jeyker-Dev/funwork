<?php

use App\Actions\AiConversations\BuildAiChatMessagesAction;
use App\Actions\AiConversations\RetryAiReplyAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\AiConversations\SwitchAiConversationSourceAction;
use App\Actions\Auth\CreateApiTokenAction;
use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Actions\Projects\BuildProjectContextAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

function createPairedAskFor(User $user, ?Project $project = null, string $question = 'Explain the task model.'): array
{
    $project ??= Project::factory()->for($user, 'owner')->create(['name' => 'Keystone']);
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'name' => 'Dev-Laptop',
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $conversation = app(StartAiConversationAction::class)($user, $project, $device);
    $assistantMessage = app(SendAiMessageAction::class)($conversation, $user, $question);

    return [$device, $plainToken, $conversation, $assistantMessage, $project];
}

it('returns project_id, capped history, question, and project context for the owning device', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create(['name' => 'Alpha']);
    Task::factory()->for($project)->create(['title' => 'Ship F3']);

    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $conversation = app(StartAiConversationAction::class)($user, $project, $device);

    // Very old message that should be dropped once history exceeds MAX_HISTORY_CHARS.
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => str_repeat('a', BuildAiChatMessagesAction::MAX_HISTORY_CHARS),
    ]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Recent user turn',
    ]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Recent assistant turn',
    ]);
    $failedAssistant = AiMessage::factory()->failed('Ignored failed turn')->create([
        'ai_conversation_id' => $conversation->id,
    ]);

    $pending = app(SendAiMessageAction::class)($conversation, $user, 'What is next?');
    $expectedContext = app(BuildProjectContextAction::class)($project, $user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.asks.show', ['message' => $pending->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'ask' => [
                'id' => $pending->id,
                'ai_conversation_id' => $conversation->id,
                'project_id' => $project->id,
                'status' => AiMessageStatus::Pending->value,
                'project_context' => $expectedContext,
                'history' => [
                    ['role' => 'user', 'content' => 'Recent user turn'],
                    ['role' => 'assistant', 'content' => 'Recent assistant turn'],
                ],
                'question' => 'What is next?',
                'previous_assistant_message_id' => $failedAssistant->id,
                'task_id' => null,
                'plan_steps' => [],
            ],
        ]);
});

it('returns the linked task id and its steps in position order for the companion prompt', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create(['name' => 'Alpha']);
    $task = Task::factory()->for($project)->create(['title' => 'Live plan']);
    TaskStep::factory()->for($task)->create(['title' => 'Second step', 'position' => 1]);
    TaskStep::factory()->for($task)->create(['title' => 'First step', 'position' => 0]);

    [$device, $plainToken, $conversation, $assistantMessage] = createPairedAskFor($user, $project);
    $conversation->update(['task_id' => $task->id]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.asks.show', ['message' => $assistantMessage->id]))
        ->assertSuccessful()
        ->assertJsonPath('ask.task_id', $task->id)
        ->assertJsonPath('ask.plan_steps', ['First step', 'Second step']);
});

it('reports no previous assistant message for the first question of a conversation', function () {
    $user = User::factory()->create();
    [$device, $plainToken, , $assistantMessage] = createPairedAskFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.asks.show', ['message' => $assistantMessage->id]))
        ->assertSuccessful()
        ->assertJsonPath('ask.previous_assistant_message_id', null);
});

it('enforces auth and strict device scoping on all ask companion endpoints', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    [$deviceA, $tokenA, $conversationA, $messageA, $projectA] = createPairedAskFor($userA);

    // Second device owned by the SAME userA.
    $sameUserOtherToken = CompanionDevice::generatePlainTextToken();
    $sameUserOtherDevice = CompanionDevice::factory()
        ->for($userA)
        ->withPlainTextToken($sameUserOtherToken)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$projectA->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    // Another user's device.
    [, $tokenB] = createPairedAskFor($userB);
    $apiToken = app(CreateApiTokenAction::class)($userA, 'MCP Client')->plainTextToken;

    $endpoints = [
        ['GET', route('companion.asks.show', ['message' => $messageA->id]), []],
        ['POST', route('companion.asks.chunks.store', ['message' => $messageA->id]), ['chunks' => [['sequence' => 1, 'text' => 'Hello']]]],
        ['POST', route('companion.asks.finish', ['message' => $messageA->id]), ['status' => AiMessageStatus::Completed->value]],
    ];

    foreach ($endpoints as [$method, $url, $payload]) {
        // Unauthenticated -> 401.
        $this->withoutHeader('Authorization')
            ->json($method, $url, $payload)
            ->assertUnauthorized();

        // MCP API token -> 401.
        $this->withHeader('Authorization', 'Bearer '.$apiToken)
            ->json($method, $url, $payload)
            ->assertUnauthorized();

        // Same user's other device -> 404.
        $this->withHeader('Authorization', 'Bearer '.$sameUserOtherToken)
            ->json($method, $url, $payload)
            ->assertNotFound();

        // Other user's device -> 404.
        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->json($method, $url, $payload)
            ->assertNotFound();
    }

    // Revoked owning device -> 401.
    app(RevokeCompanionDeviceAction::class)($userA, $deviceA);
    foreach ($endpoints as [$method, $url, $payload]) {
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->json($method, $url, $payload)
            ->assertUnauthorized();
    }

    // After switching device on retry, old device gets 404 and new device gets 200.
    $freshTokenA = CompanionDevice::generatePlainTextToken();
    $deviceA2 = CompanionDevice::factory()
        ->for($userA)
        ->withPlainTextToken($freshTokenA)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$projectA->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);
    $messageA->markFailed('Timed out');
    app(SwitchAiConversationSourceAction::class)($conversationA->fresh(), $userA, $sameUserOtherDevice);
    app(RetryAiReplyAction::class)($messageA->fresh(), $userA);

    $this->withHeader('Authorization', 'Bearer '.$freshTokenA)
        ->getJson(route('companion.asks.show', ['message' => $messageA->id]))
        ->assertNotFound();

    $this->withHeader('Authorization', 'Bearer '.$sameUserOtherToken)
        ->getJson(route('companion.asks.show', ['message' => $messageA->id]))
        ->assertSuccessful();
});

it('appends ordered chunks preserving whitespace, strips file:// markdown links, and rejects out-of-order or oversized batches', function () {
    $user = User::factory()->create();
    [, $plainToken, , $message] = createPairedAskFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [
                ['sequence' => 1, 'text' => 'Check '],
                ['sequence' => 2, 'text' => '[Task.php](file:///Users/jeyker/repo/app/Models/Task.php) '],
                ['sequence' => 3, 'text' => "\n\n[web.php]"],
                ['sequence' => 4, 'text' => '(file:///Users/jeyker/repo/routes/web.php).'],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('appended', 4)
        ->assertJsonPath('last_sequence', 4)
        ->assertJsonPath('message_status', AiMessageStatus::Pending->value);

    expect($message->fresh()->content)->toBe("Check Task.php \n\nweb.php.")
        ->and($message->fresh()->last_chunk_sequence)->toBe(4);

    // Duplicate sequence against persisted state rejected.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [
                ['sequence' => 4, 'text' => 'dup'],
            ],
        ])
        ->assertUnprocessable();

    // Non-increasing sequence inside batch rejected atomically.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [
                ['sequence' => 5, 'text' => 'valid'],
                ['sequence' => 5, 'text' => 'dup'],
            ],
        ])
        ->assertUnprocessable();

    expect($message->fresh()->last_chunk_sequence)->toBe(4);

    // Oversized single request rejected by named constant.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [
                ['sequence' => 5, 'text' => str_repeat('a', AiMessage::MAX_CHUNK_REQUEST_BYTES + 1)],
            ],
        ])
        ->assertUnprocessable();
});

it('finishes as completed with Antigravity label, usage, and sanitized relative files_read, or failed with reason', function () {
    $user = User::factory()->create();
    [$device, $plainToken, , $message] = createPairedAskFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [
                ['sequence' => 1, 'text' => 'Answered from repo.'],
            ],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
            'usage' => ['input_tokens' => 420, 'output_tokens' => 110],
            'files_read' => [
                './app/Models/Task.php',
                'routes/../routes/web.php',
                'app/Models/Task.php', // duplicate after normalization
                '/etc/passwd',
                '/Users/jeyker/repo/app/Models/User.php',
                'C:\\Users\\jeyker\\secret.txt',
                '\\\\server\\share\\secret.txt',
                'file:///etc/hosts',
                '~/.gemini/settings.json',
                '../other-repo/.env',
                'app/../../outside.txt',
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('message.status', AiMessageStatus::Completed->value)
        ->assertJsonPath('message.model', AiMessage::ANTIGRAVITY_MODEL_LABEL)
        ->assertJsonPath('message.files_read', [
            'app/Models/Task.php',
            'routes/web.php',
        ]);

    $fresh = $message->fresh();
    $job = CompanionJob::query()
        ->where('companion_device_id', $device->id)
        ->where('type', CompanionJobType::AskAgent)
        ->firstOrFail();

    expect($fresh->status)->toBe(AiMessageStatus::Completed)
        ->and($fresh->model)->toBe(AiMessage::ANTIGRAVITY_MODEL_LABEL)
        ->and($fresh->usage)->toBe(['input_tokens' => 420, 'output_tokens' => 110])
        ->and($fresh->files_read)->toBe(['app/Models/Task.php', 'routes/web.php'])
        ->and($job->status)->toBe(CompanionJobStatus::Completed);

    // Cannot append chunks or finish again once completed (409).
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [['sequence' => 2, 'text' => 'late']],
        ])
        ->assertConflict();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
        ])
        ->assertConflict();

    // Failed finish stores error reason.
    [, $plainToken2, , $failedMessage] = createPairedAskFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken2)
        ->postJson(route('companion.asks.finish', ['message' => $failedMessage->id]), [
            'status' => AiMessageStatus::Failed->value,
            'failure_reason' => 'agy exited with status 1.',
        ])
        ->assertSuccessful()
        ->assertJsonPath('message.status', AiMessageStatus::Failed->value);

    expect($failedMessage->fresh()->status)->toBe(AiMessageStatus::Failed)
        ->and($failedMessage->fresh()->error)->toBe('agy exited with status 1.');
});

it('caps files_read at MAX_FILES_READ and enforces per-device rate limit', function () {
    $user = User::factory()->create();
    [, $plainToken, , $message] = createPairedAskFor($user);

    $manyFiles = [];
    for ($i = 1; $i <= AiMessage::MAX_FILES_READ + 10; $i++) {
        $manyFiles[] = "app/File{$i}.php";
    }

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
            'files_read' => $manyFiles,
        ])
        ->assertSuccessful();

    expect($message->fresh()->files_read)->toHaveCount(AiMessage::MAX_FILES_READ);

    // Rate limit check on ask endpoint.
    for ($attempt = 1; $attempt <= AppendAgentRunEventsAction::MAX_ATTEMPTS_PER_MINUTE - 1; $attempt++) {
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson(route('companion.asks.show', ['message' => $message->id]))
            ->assertSuccessful();
    }

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.asks.show', ['message' => $message->id]))
        ->assertTooManyRequests();
});

it('stores model_used and optional timing metrics on finish and rejects negative timings', function () {
    $user = User::factory()->create();
    [$device, $plainToken, , $message] = createPairedAskFor($user);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
            'pickup_ms' => -5,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('pickup_ms');

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [['sequence' => 1, 'text' => 'Answered quickly.']],
        ])
        ->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
            'model_used' => 'gemini-4-neon-low',
            'pickup_ms' => 1240,
            'setup_ms' => 2850,
            'answer_ms' => 15400,
        ])
        ->assertSuccessful()
        ->assertJsonPath('message.model', 'gemini-4-neon-low');

    $fresh = $message->fresh();

    expect($fresh->model)->toBe('gemini-4-neon-low')
        ->and($fresh->pickup_ms)->toBe(1240)
        ->and($fresh->setup_ms)->toBe(2850)
        ->and($fresh->answer_ms)->toBe(15400);
});
