<?php

use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\Companion\AppendCompanionAskChunksAction;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Events\AskChunksAppended;
use App\Exceptions\Companion\AskChunkPayloadTooLargeException;
use App\Exceptions\Companion\InvalidAskChunkSequenceException;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function makePendingAskContext(): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create(['name' => 'Keystone']);
    $device = CompanionDevice::factory()
        ->for($user)
        ->create([
            'name' => 'Dev-Laptop',
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    $conversation = app(StartAiConversationAction::class)($user, $project, $device);
    $message = app(SendAiMessageAction::class)($conversation, $user, 'Stream the response.');

    return [$device, $conversation, $message];
}

it('dispatches AskChunksAppended events in sequence order after committing appended chunks', function () {
    Event::fake([AskChunksAppended::class]);

    [$device, $conversation, $message] = makePendingAskContext();

    app(AppendCompanionAskChunksAction::class)($device, $message->id, [
        ['sequence' => 1, 'text' => 'First chunk. '],
        ['sequence' => 2, 'text' => 'Second chunk.'],
    ]);

    Event::assertDispatchedTimes(AskChunksAppended::class, 2);

    $dispatched = Event::dispatched(AskChunksAppended::class)
        ->map(fn (array $arguments): AskChunksAppended => $arguments[0])
        ->values();

    expect($dispatched[0]->conversationId)->toBe($conversation->id)
        ->and($dispatched[0]->messageId)->toBe($message->id)
        ->and($dispatched[0]->sequence)->toBe(1)
        ->and($dispatched[0]->text)->toBe('First chunk. ')
        ->and($dispatched[1]->conversationId)->toBe($conversation->id)
        ->and($dispatched[1]->messageId)->toBe($message->id)
        ->and($dispatched[1]->sequence)->toBe(2)
        ->and($dispatched[1]->text)->toBe('Second chunk.');
});

it('dispatches no AskChunksAppended events when the message is cancelled', function () {
    Event::fake([AskChunksAppended::class]);

    [$device, , $message] = makePendingAskContext();
    $message->markCancelled();

    $result = app(AppendCompanionAskChunksAction::class)($device, $message->id, [
        ['sequence' => 1, 'text' => 'Ignored chunk'],
    ]);

    expect($result)->toBe([
        'appended' => 0,
        'last_sequence' => 0,
        'message_status' => AiMessageStatus::Cancelled->value,
        'cancel_requested' => true,
    ]);

    Event::assertNotDispatched(AskChunksAppended::class);
});

it('dispatches no AskChunksAppended events when an append throws for out-of-sequence or oversized chunks', function () {
    Event::fake([AskChunksAppended::class]);

    [$device, , $message] = makePendingAskContext();
    $message->update(['last_chunk_sequence' => 2]);

    expect(fn () => app(AppendCompanionAskChunksAction::class)($device, $message->id, [
        ['sequence' => 2, 'text' => 'Duplicate sequence'],
    ]))->toThrow(InvalidAskChunkSequenceException::class);

    Event::assertNotDispatched(AskChunksAppended::class);

    expect(fn () => app(AppendCompanionAskChunksAction::class)($device, $message->id, [
        ['sequence' => 3, 'text' => str_repeat('a', AiMessage::MAX_CHUNK_REQUEST_BYTES + 1)],
    ]))->toThrow(AskChunkPayloadTooLargeException::class);

    Event::assertNotDispatched(AskChunksAppended::class);

    $message->update(['content' => str_repeat('x', AiMessage::MAX_CONTENT_BYTES - 5)]);

    expect(fn () => app(AppendCompanionAskChunksAction::class)($device, $message->id, [
        ['sequence' => 3, 'text' => '123456'],
    ]))->toThrow(AskChunkPayloadTooLargeException::class);

    Event::assertNotDispatched(AskChunksAppended::class);
});

it('returns the expected summary payload and strips local file links on append', function () {
    Event::fake([AskChunksAppended::class]);

    [$device, , $message] = makePendingAskContext();

    $result = app(AppendCompanionAskChunksAction::class)($device, $message->id, [
        ['sequence' => 1, 'text' => 'See [Task.php](file:///repo/app/Models/Task.php) '],
        ['sequence' => 2, 'text' => 'for details.'],
    ]);

    expect($result)->toBe([
        'appended' => 2,
        'last_sequence' => 2,
        'message_status' => AiMessageStatus::Pending->value,
        'cancel_requested' => false,
    ]);

    expect($message->fresh()->content)->toBe('See Task.php for details.')
        ->and($message->fresh()->last_chunk_sequence)->toBe(2);
});

it('waits until an outer transaction commits before dispatching AskChunksAppended events', function () {
    Event::fake([AskChunksAppended::class]);

    [$device, $conversation, $message] = makePendingAskContext();

    DB::transaction(function () use ($device, $message): void {
        app(AppendCompanionAskChunksAction::class)($device, $message->id, [
            ['sequence' => 1, 'text' => 'Nested chunk 1. '],
            ['sequence' => 2, 'text' => 'Nested chunk 2.'],
        ]);

        Event::assertNotDispatched(AskChunksAppended::class);
    });

    Event::assertDispatchedTimes(AskChunksAppended::class, 2);
    Event::assertDispatched(
        AskChunksAppended::class,
        fn (AskChunksAppended $event): bool => $event->conversationId === $conversation->id
            && $event->messageId === $message->id
            && $event->sequence === 1
            && $event->text === 'Nested chunk 1. ',
    );
    Event::assertDispatched(
        AskChunksAppended::class,
        fn (AskChunksAppended $event): bool => $event->conversationId === $conversation->id
            && $event->messageId === $message->id
            && $event->sequence === 2
            && $event->text === 'Nested chunk 2.',
    );
});
