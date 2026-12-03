<?php

use App\Actions\AiConversations\StartAiConversationAction;
use App\Events\AskChunksAppended;
use App\Models\AiConnection;
use App\Models\Project;
use App\Models\User;

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-app-key',
        'broadcasting.connections.reverb.secret' => 'test-app-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app-id',
    ]);

    require base_path('routes/channels.php');
});

it('authorizes the conversation owner to subscribe to its channel', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $conversation = app(StartAiConversationAction::class)($owner, $project);

    $this->actingAs($owner)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-'.AskChunksAppended::channelName($conversation->id),
        ])
        ->assertOk();
});

it('refuses another user subscribing to the conversation channel', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $conversation = app(StartAiConversationAction::class)($owner, $project);

    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-'.AskChunksAppended::channelName($conversation->id),
        ])
        ->assertForbidden();
});

it('refuses a subscription to a conversation that does not exist', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-'.AskChunksAppended::channelName(999_999),
        ])
        ->assertForbidden();
});

it('broadcasts the chunk on the private conversation channel with its sequence', function () {
    $event = new AskChunksAppended(conversationId: 7, messageId: 42, sequence: 3, text: 'hola');

    expect($event->broadcastOn())->toHaveCount(1)
        ->and($event->broadcastOn()[0]->name)->toBe('private-conversation.7')
        ->and($event->broadcastAs())->toBe('ask.chunks.appended')
        ->and($event->sequence)->toBe(3)
        ->and($event->messageId)->toBe(42);
});
