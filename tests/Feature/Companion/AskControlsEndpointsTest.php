<?php

use App\Actions\AiConversations\CancelAiReplyAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\Auth\CreateApiTokenAction;
use App\Actions\Companion\DecideAskPermissionAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Console\Commands\ExpireAgentRunsCommand;
use App\Enums\AgentPermissionStatus;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Exceptions\Companion\AgentPermissionAlreadyDecidedException;
use App\Exceptions\Companion\AgentPermissionExpiredException;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Exceptions\Companion\InvalidAgentPermissionOptionException;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

function setupAskDevice(User $user, string $question = 'Inspect the repository.'): array
{
    $project = Project::factory()->for($user, 'owner')->create(['name' => 'Keystone']);
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'name' => 'Dev-MacBook',
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $conversation = app(StartAiConversationAction::class)($user, $project, $device);
    $assistantMessage = app(SendAiMessageAction::class)($conversation, $user, $question);

    return [$device, $plainToken, $conversation, $assistantMessage, $project];
}

it('reports ask permissions, enforces device scoping and duplicates, delivers decisions once, and expires stale approvals', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    [$deviceA, $tokenA, , $messageA, $projectA] = setupAskDevice($owner);
    [, $tokenB] = setupAskDevice($otherUser);

    $otherOwnToken = CompanionDevice::generatePlainTextToken();
    CompanionDevice::factory()
        ->for($owner)
        ->withPlainTextToken($otherOwnToken)
        ->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$projectA->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $apiToken = app(CreateApiTokenAction::class)($owner, 'MCP')->plainTextToken;

    $payload = [
        'acp_request_id' => 'tc-ask-1',
        'title' => 'php artisan test --compact',
        'kind' => 'execute',
        'options' => [
            ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
            ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
        ],
    ];

    // Another user's device and same user's other device get 404.
    $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->postJson(route('companion.asks.permissions.store', ['message' => $messageA->id]), $payload)
        ->assertNotFound();

    $this->withHeader('Authorization', 'Bearer '.$otherOwnToken)
        ->postJson(route('companion.asks.permissions.store', ['message' => $messageA->id]), $payload)
        ->assertNotFound();

    $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->getJson(route('companion.asks.permissions.decisions', ['message' => $messageA->id]))
        ->assertNotFound();

    // Non-companion token gets 401.
    $this->withHeader('Authorization', 'Bearer '.$apiToken)
        ->postJson(route('companion.asks.permissions.store', ['message' => $messageA->id]), $payload)
        ->assertUnauthorized();

    // Owning device reports pending permission -> 201.
    $reportResponse = $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->postJson(route('companion.asks.permissions.store', ['message' => $messageA->id]), $payload)
        ->assertCreated()
        ->assertJsonPath('permission.acp_request_id', 'tc-ask-1')
        ->assertJsonPath('permission.kind', 'execute')
        ->assertJsonPath('permission.title', 'php artisan test --compact')
        ->assertJsonPath('permission.status', AgentPermissionStatus::Pending->value);

    // Duplicate acp_request_id for the same message is rejected (409).
    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->postJson(route('companion.asks.permissions.store', ['message' => $messageA->id]), $payload)
        ->assertConflict();

    // Before decision: decisions array is empty, cancel_requested is false.
    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->getJson(route('companion.asks.permissions.decisions', ['message' => $messageA->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'cancel_requested' => false,
            'decisions' => [],
        ]);

    $permission = AiMessagePermission::query()->findOrFail($reportResponse->json('permission.id'));

    // Non-owner cannot decide; invalid option rejected.
    expect(fn () => app(DecideAskPermissionAction::class)($otherUser, $permission, 'allow'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(DecideAskPermissionAction::class)($owner, $permission, 'allow_forever'))
        ->toThrow(InvalidAgentPermissionOptionException::class);

    // Owner decides with offered option.
    $decided = app(DecideAskPermissionAction::class)($owner, $permission, 'allow');

    expect($decided->status)->toBe(AgentPermissionStatus::Allowed)
        ->and($decided->chosen_option_id)->toBe('allow')
        ->and($decided->decided_by)->toBe($owner->id);

    // Second decision fails cleanly without overwriting.
    expect(fn () => app(DecideAskPermissionAction::class)($owner, $permission, 'deny'))
        ->toThrow(AgentPermissionAlreadyDecidedException::class);

    // Decisions poll delivers once.
    $firstPoll = $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->getJson(route('companion.asks.permissions.decisions', ['message' => $messageA->id]))
        ->assertSuccessful();

    expect($firstPoll->json('cancel_requested'))->toBeFalse()
        ->and($firstPoll->json('decisions'))->toHaveCount(1)
        ->and($firstPoll->json('decisions.0.id'))->toBe($permission->id)
        ->and($firstPoll->json('decisions.0.acp_request_id'))->toBe('tc-ask-1')
        ->and($firstPoll->json('decisions.0.status'))->toBe(AgentPermissionStatus::Allowed->value)
        ->and($firstPoll->json('decisions.0.chosen_option_id'))->toBe('allow');

    // Second poll does not deliver again.
    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->getJson(route('companion.asks.permissions.decisions', ['message' => $messageA->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'cancel_requested' => false,
            'decisions' => [],
        ]);

    // Timeout expiry: an expired pending permission transitions to Expired and cannot be decided.
    $expiredResponse = $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->postJson(route('companion.asks.permissions.store', ['message' => $messageA->id]), [
            'acp_request_id' => 'tc-ask-2',
            'title' => 'MCP · engram · mem_search',
            'kind' => 'execute',
            'options' => [
                ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
                ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
            ],
        ])
        ->assertCreated();

    $expiredPermission = AiMessagePermission::query()->findOrFail($expiredResponse->json('permission.id'));
    $this->travel(AiMessagePermission::DECISION_TIMEOUT_SECONDS + 1)->seconds();

    expect(fn () => app(DecideAskPermissionAction::class)($owner, $expiredPermission, 'allow'))
        ->toThrow(AgentPermissionExpiredException::class);

    expect($expiredPermission->fresh()->status)->toBe(AgentPermissionStatus::Expired);

    // Command expires stale pending ask permissions too.
    $stalePermission = AiMessagePermission::factory()->for($messageA, 'aiMessage')->expired()->create();
    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();
    expect($stalePermission->fresh()->status)->toBe(AgentPermissionStatus::Expired);

    // Revoked device gets 401.
    app(RevokeCompanionDeviceAction::class)($owner, $deviceA);
    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->getJson(route('companion.asks.permissions.decisions', ['message' => $messageA->id]))
        ->assertUnauthorized();
});

it('rejects reporting or deciding permissions once an ask message has finished or been cancelled', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $permission = AiMessagePermission::factory()->for($message, 'aiMessage')->create();
    $message->markCompleted('Done', 'gemini-4-neon-high');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.permissions.store', ['message' => $message->id]), [
            'acp_request_id' => 'tc-late',
            'title' => 'ls -la',
            'kind' => 'execute',
            'options' => [
                ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
            ],
        ])
        ->assertConflict();

    expect(fn () => app(DecideAskPermissionAction::class)($owner, $permission->fresh(), 'allow'))
        ->toThrow(AskMessageAlreadyFinishedException::class);
});

it('stores sanitized tools_used on finish, derives skills server-side, drops absolute paths, and enforces caps', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [['sequence' => 1, 'text' => 'Checked skills and MCP tools.']],
        ])
        ->assertCreated();

    $manyMcp = [];
    for ($i = 1; $i <= AiMessage::MAX_MCP_CALLS + 5; $i++) {
        $manyMcp[] = ['server' => 'engram', 'tool' => "tool_{$i}", 'outcome' => 'allowed'];
    }

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
            'model_used' => 'gemini-4-neon-high',
            'tools_used' => [
                'files_read' => [
                    '.agents/skills/clean-code/SKILL.md',
                    '.claude/skills/pest-testing/SKILL.md',
                    'nested/.gemini/skills/ui-design/SKILL.md',
                    '/Users/jeyker/.gemini/skills/secret-skill/SKILL.md',
                    '~/.claude/skills/home-skill/SKILL.md',
                    '../outside/.agents/skills/escape-skill/SKILL.md',
                    'app/Models/AiMessage.php',
                ],
                'mcp_calls' => $manyMcp,
                'commands' => [
                    ['text' => 'php artisan test --compact', 'outcome' => 'allowed'],
                    ['text' => 'rm -rf /tmp/test', 'outcome' => 'denied'],
                ],
            ],
        ])
        ->assertSuccessful();

    $fresh = $message->fresh();

    expect($fresh->files_read)->toBe([
        '.agents/skills/clean-code/SKILL.md',
        '.claude/skills/pest-testing/SKILL.md',
        'nested/.gemini/skills/ui-design/SKILL.md',
        'app/Models/AiMessage.php',
    ])
        ->and($fresh->tools_used['skills'] ?? [])->toBe([
            'clean-code',
            'pest-testing',
            'ui-design',
        ])
        ->and($fresh->tools_used['mcp_calls'] ?? [])->toHaveCount(AiMessage::MAX_MCP_CALLS)
        ->and($fresh->tools_used['commands'] ?? [])->toBe([
            ['text' => 'php artisan test --compact', 'outcome' => 'allowed'],
            ['text' => 'rm -rf /tmp/test', 'outcome' => 'denied'],
        ]);
});

it('rejects invalid outcomes in tools_used on finish', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
            'tools_used' => [
                'mcp_calls' => [
                    ['server' => 'engram', 'tool' => 'mem_search', 'outcome' => 'bogus'],
                ],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tools_used.mcp_calls.0.outcome');
});

it('delivers cancel_requested on decisions and chunks after cancel, keeps partial text, and blocks late completion', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [['sequence' => 1, 'text' => 'Partial answer so far']],
        ])
        ->assertCreated()
        ->assertJsonPath('cancel_requested', false);

    app(CancelAiReplyAction::class)($message->fresh(), $owner);

    // Decisions poll surfaces cancel_requested = true.
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson(route('companion.asks.permissions.decisions', ['message' => $message->id]))
        ->assertSuccessful()
        ->assertExactJson([
            'cancel_requested' => true,
            'decisions' => [],
        ]);

    // Chunks endpoint surfaces cancel_requested = true without overwriting partial text.
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.chunks.store', ['message' => $message->id]), [
            'chunks' => [['sequence' => 2, 'text' => ' late text']],
        ])
        ->assertSuccessful()
        ->assertJsonPath('cancel_requested', true)
        ->assertJsonPath('appended', 0)
        ->assertJsonPath('message_status', AiMessageStatus::Cancelled->value);

    // Show endpoint reflects cancelled status.
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson(route('companion.asks.show', ['message' => $message->id]))
        ->assertSuccessful()
        ->assertJsonPath('ask.status', AiMessageStatus::Cancelled->value);

    // Late finish as completed is rejected (409), preserving partial text and cancelled status.
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Completed->value,
        ])
        ->assertConflict();

    // Acknowledging finish as cancelled succeeds idempotently without modifying partial content.
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.asks.finish', ['message' => $message->id]), [
            'status' => AiMessageStatus::Cancelled->value,
        ])
        ->assertSuccessful()
        ->assertJsonPath('message.status', AiMessageStatus::Cancelled->value);

    expect($message->fresh()->status)->toBe(AiMessageStatus::Cancelled)
        ->and($message->fresh()->content)->toBe('Partial answer so far');
});

function askPermissionPayload(array $overrides = []): array
{
    return array_merge([
        'acp_request_id' => 'tc-folder-'.fake()->unique()->numerify('####'),
        'title' => 'find . -name "*.php"',
        'kind' => 'execute',
        'options' => [
            ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
            ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
        ],
    ], $overrides);
}

it('stores the folder the command runs in with the ask permission', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['folder' => '/home/dev/Work/keystone']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->folder)->toBe('/home/dev/Work/keystone');
});

it('stores a null folder when an older companion does not send one', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->folder)->toBeNull();
});

it('does not validate the folder against any repository path', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['folder' => '/home/dev/Work/some-other-repo']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->folder)->toBe('/home/dev/Work/some-other-repo');
});

it('rejects a folder that is not an absolute path', function (string $folder) {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['folder' => $folder]),
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('folder');

    expect(AiMessagePermission::query()->count())->toBe(0);
})->with([
    'relative path' => 'Work/keystone',
    'parent traversal' => '../keystone',
    'too long' => '/'.str_repeat('a', AiMessagePermission::MAX_FOLDER_LENGTH),
]);
