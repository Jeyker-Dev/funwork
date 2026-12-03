<?php

use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\Companion\DecideAskPermissionAction;
use App\Actions\Companion\ReportAskPermissionAction;
use App\Data\Companion\ReportAgentRunPermissionData;
use App\Enums\AgentPermissionStatus;
use App\Enums\CompanionAgentCli;
use App\Events\AskChunksAppended;
use App\Events\AskPermissionCreated;
use App\Events\AskPermissionDecided;
use App\Exceptions\Companion\AgentPermissionAlreadyDecidedException;
use App\Exceptions\Companion\DuplicateAgentPermissionRequestException;
use App\Models\AiConnection;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function createAskPermissionContext(): array
{
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create(['name' => 'Keystone']);
    $device = CompanionDevice::factory()
        ->for($owner)
        ->create([
            'name' => 'Dev-Laptop',
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device);
    $message = app(SendAiMessageAction::class)($conversation, $owner, 'Run tests.');

    return [$owner, $device, $conversation, $message];
}

function makePermissionInput(string $requestId = 'tc-perm-1'): ReportAgentRunPermissionData
{
    return new ReportAgentRunPermissionData(
        acpRequestId: $requestId,
        title: 'php artisan test --compact',
        kind: 'execute',
        options: [
            ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
            ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
        ],
    );
}

it('broadcasts AskPermissionCreated and AskPermissionDecided on the private conversation channel without secrets', function () {
    $created = new AskPermissionCreated(
        conversationId: 7,
        messageId: 42,
        permissionId: 99,
        status: AgentPermissionStatus::Pending->value,
    );

    expect($created->broadcastOn())->toHaveCount(1)
        ->and($created->broadcastOn()[0]->name)->toBe('private-conversation.7')
        ->and($created->broadcastAs())->toBe('ask.permission.created')
        ->and($created->broadcastWith())->toBe([
            'conversationId' => 7,
            'messageId' => 42,
            'permissionId' => 99,
            'status' => AgentPermissionStatus::Pending->value,
        ]);

    $decided = new AskPermissionDecided(
        conversationId: 7,
        messageId: 42,
        permissionId: 99,
        status: AgentPermissionStatus::Allowed->value,
        optionId: 'allow',
    );

    expect($decided->broadcastOn())->toHaveCount(1)
        ->and($decided->broadcastOn()[0]->name)->toBe('private-conversation.7')
        ->and($decided->broadcastAs())->toBe('ask.permission.decided')
        ->and($decided->broadcastWith())->toBe([
            'conversationId' => 7,
            'messageId' => 42,
            'permissionId' => 99,
            'status' => AgentPermissionStatus::Allowed->value,
            'optionId' => 'allow',
        ]);
});

it('authorizes only the conversation owner and refuses other users with 403 on the permission channel', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-app-key',
        'broadcasting.connections.reverb.secret' => 'test-app-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app-id',
    ]);

    require base_path('routes/channels.php');

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $conversation = app(StartAiConversationAction::class)($owner, $project);
    $channelName = 'private-'.AskChunksAppended::channelName($conversation->id);

    $this->actingAs($owner)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channelName,
        ])
        ->assertOk();

    $this->actingAs($otherUser)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channelName,
        ])
        ->assertForbidden();
});

it('dispatches AskPermissionCreated only after the outer transaction commits and never on duplicate requests', function () {
    Event::fake([AskPermissionCreated::class]);

    [, $device, $conversation, $message] = createAskPermissionContext();
    $permission = null;

    DB::transaction(function () use ($device, $message, &$permission): void {
        $permission = app(ReportAskPermissionAction::class)($device, $message->id, makePermissionInput('tc-1'));

        Event::assertNotDispatched(AskPermissionCreated::class);
    });

    Event::assertDispatchedTimes(AskPermissionCreated::class, 1);
    Event::assertDispatched(
        AskPermissionCreated::class,
        fn (AskPermissionCreated $event): bool => $event->conversationId === $conversation->id
            && $event->messageId === $message->id
            && $event->permissionId === $permission->id
            && $event->status === AgentPermissionStatus::Pending->value,
    );

    expect(fn () => app(ReportAskPermissionAction::class)($device, $message->id, makePermissionInput('tc-1')))
        ->toThrow(DuplicateAgentPermissionRequestException::class);

    Event::assertDispatchedTimes(AskPermissionCreated::class, 1);
});

it('dispatches AskPermissionDecided only after the outer transaction commits and never on a second decision', function () {
    Event::fake([AskPermissionCreated::class, AskPermissionDecided::class]);

    [$owner, $device, $conversation, $message] = createAskPermissionContext();
    $permission = app(ReportAskPermissionAction::class)($device, $message->id, makePermissionInput('tc-decide-1'));

    DB::transaction(function () use ($owner, $permission): void {
        app(DecideAskPermissionAction::class)($owner, $permission, 'allow');

        Event::assertNotDispatched(AskPermissionDecided::class);
    });

    Event::assertDispatchedTimes(AskPermissionDecided::class, 1);
    Event::assertDispatched(
        AskPermissionDecided::class,
        fn (AskPermissionDecided $event): bool => $event->conversationId === $conversation->id
            && $event->messageId === $message->id
            && $event->permissionId === $permission->id
            && $event->status === AgentPermissionStatus::Allowed->value
            && $event->optionId === 'allow',
    );

    expect(fn () => app(DecideAskPermissionAction::class)($owner, $permission->fresh(), 'deny'))
        ->toThrow(AgentPermissionAlreadyDecidedException::class);

    Event::assertDispatchedTimes(AskPermissionDecided::class, 1);
});

it('dispatches no AskPermissionDecided event when an outer transaction rolls back', function () {
    Event::fake([AskPermissionCreated::class, AskPermissionDecided::class]);

    [$owner, $device, , $message] = createAskPermissionContext();
    $permission = app(ReportAskPermissionAction::class)($device, $message->id, makePermissionInput('tc-rollback-1'));

    try {
        DB::transaction(function () use ($owner, $permission): void {
            app(DecideAskPermissionAction::class)($owner, $permission, 'deny');

            throw new RuntimeException('Simulated outer failure');
        });
    } catch (RuntimeException) {
    }

    expect($permission->fresh()->status)->toBe(AgentPermissionStatus::Pending);
    Event::assertNotDispatched(AskPermissionDecided::class);
});
