<?php

use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\Companion\FinishCompanionAskAction;
use App\Data\Companion\FinishCompanionAskData;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Events\AskChunksAppended;
use App\Events\AskMessageFinished;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Exceptions\Companion\AskMessageNotFoundException;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

function makeFinishAskContext(): array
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
    $message = app(SendAiMessageAction::class)($conversation, $user, 'Finish the response.');

    return [$user, $project, $device, $conversation, $message];
}

it('broadcasts AskMessageFinished on the private conversation channel with the expected payload', function () {
    $event = new AskMessageFinished(
        conversationId: 7,
        messageId: 42,
        status: AiMessageStatus::Completed->value,
    );

    expect($event->broadcastOn())->toHaveCount(1)
        ->and($event->broadcastOn()[0]->name)->toBe('private-'.AskChunksAppended::channelName(7))
        ->and($event->broadcastAs())->toBe('ask.message.finished')
        ->and($event->broadcastWith())->toBe([
            'conversationId' => 7,
            'messageId' => 42,
            'status' => AiMessageStatus::Completed->value,
        ]);
});

it('dispatches AskMessageFinished after commit when finishing an ask with any terminal status', function (AiMessageStatus $terminalStatus) {
    Event::fake([AskMessageFinished::class]);

    [, , $device, $conversation, $message] = makeFinishAskContext();

    DB::transaction(function () use ($device, $message, $terminalStatus): void {
        app(FinishCompanionAskAction::class)(
            $device,
            $message->id,
            new FinishCompanionAskData(
                status: $terminalStatus,
                failureReason: $terminalStatus === AiMessageStatus::Failed ? 'Agent failed.' : null,
            ),
        );

        Event::assertNotDispatched(AskMessageFinished::class);
    });

    Event::assertDispatchedTimes(AskMessageFinished::class, 1);
    Event::assertDispatched(
        AskMessageFinished::class,
        fn (AskMessageFinished $event): bool => $event->conversationId === $conversation->id
            && $event->messageId === $message->id
            && $event->status === $terminalStatus->value
            && $event->broadcastOn()[0]->name === 'private-'.AskChunksAppended::channelName($conversation->id)
            && $event->broadcastWith() === [
                'conversationId' => $conversation->id,
                'messageId' => $message->id,
                'status' => $terminalStatus->value,
            ],
    );
})->with([
    'completed' => AiMessageStatus::Completed,
    'failed' => AiMessageStatus::Failed,
    'cancelled' => AiMessageStatus::Cancelled,
]);

it('does not dispatch AskMessageFinished when finish is rejected for an already finished message or wrong device', function () {
    Event::fake([AskMessageFinished::class]);

    [$user, $project, $device, , $message] = makeFinishAskContext();

    $otherDevice = CompanionDevice::factory()
        ->for($user)
        ->create([
            'name' => 'Other-Laptop',
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

    expect(fn () => app(FinishCompanionAskAction::class)(
        $otherDevice,
        $message->id,
        new FinishCompanionAskData(status: AiMessageStatus::Completed),
    ))->toThrow(AskMessageNotFoundException::class);

    Event::assertNotDispatched(AskMessageFinished::class);

    $message->markCompleted('Already done.', 'gemini-4-neon-high');

    expect(fn () => app(FinishCompanionAskAction::class)(
        $device,
        $message->id,
        new FinishCompanionAskData(status: AiMessageStatus::Completed),
    ))->toThrow(AskMessageAlreadyFinishedException::class);

    Event::assertNotDispatched(AskMessageFinished::class);
});

it('does not dispatch AskMessageFinished when an outer transaction rolls back', function () {
    Event::fake([AskMessageFinished::class]);

    [, , $device, , $message] = makeFinishAskContext();

    try {
        DB::transaction(function () use ($device, $message): void {
            app(FinishCompanionAskAction::class)(
                $device,
                $message->id,
                new FinishCompanionAskData(status: AiMessageStatus::Completed),
            );

            throw new RuntimeException('Simulated rollback');
        });
    } catch (RuntimeException) {
    }

    expect($message->fresh()->status)->toBe(AiMessageStatus::Pending);
    Event::assertNotDispatched(AskMessageFinished::class);
});

it('clears hasPendingReply and thinking indicator on the Ask page when a pending message finishes', function () {
    Event::fake([AskMessageFinished::class]);

    [$user, $project, $device, $conversation, $message] = makeFinishAskContext();

    $component = Livewire::actingAs($user)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->set('echoConnected', true)
        ->assertSet('hasPendingReply', true)
        ->assertSeeHtml('wire:poll.10s')
        ->assertSee('Thinking…');

    app(FinishCompanionAskAction::class)(
        $device,
        $message->id,
        new FinishCompanionAskData(status: AiMessageStatus::Completed),
    );

    Event::assertDispatched(
        AskMessageFinished::class,
        fn (AskMessageFinished $event): bool => $event->conversationId === $conversation->id
            && $event->messageId === $message->id
            && $event->status === AiMessageStatus::Completed->value,
    );

    $component->call('$refresh')
        ->assertSet('hasPendingReply', false)
        ->assertDontSeeHtml('wire:poll')
        ->assertSeeHtml('data-pending-message-ids=""')
        ->assertDontSee('Thinking…');
});
