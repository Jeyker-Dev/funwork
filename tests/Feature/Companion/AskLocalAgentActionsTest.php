<?php

use App\Actions\AiConversations\RetryAiReplyAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\AiConversations\SwitchAiConversationSourceAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Console\Commands\ExpireAgentRunsCommand;
use App\Enums\AgentKind;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\AiConversations\AiReplyPendingException;
use App\Exceptions\AiConversations\MissingAiConnectionException;
use App\Exceptions\Companion\CompanionAgentMissingException;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Exceptions\Companion\DeviceAlreadyHasActiveAskException;
use App\Exceptions\Companion\ProjectNotLinkedToDeviceException;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;

function makeReadyAskDevice(User $user, Project $project, string $name = 'MacBook-Pro'): CompanionDevice
{
    return CompanionDevice::factory()
        ->for($user)
        ->create([
            'name' => $name,
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [
                ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
            ],
        ]);
}

it('starts a conversation with a ready companion device when no API connection exists', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $device = makeReadyAskDevice($user, $project);

    $conversation = app(StartAiConversationAction::class)($user, $project);

    expect($conversation->companion_device_id)->toBe($device->id)
        ->and($conversation->ai_connection_id)->toBeNull();

    // Still throws when neither connection nor ready device exists.
    $device->update(['last_seen_at' => now()->subMinutes(5)]);

    expect(fn () => app(StartAiConversationAction::class)($user, $project))
        ->toThrow(MissingAiConnectionException::class);
});

it('creates a pending assistant message and an ids-only AskAgent job without dispatching GenerateAiReplyJob', function () {
    Queue::fake();
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $device = makeReadyAskDevice($user, $project, 'Studio-Mac');

    $conversation = app(StartAiConversationAction::class)($user, $project, $device);
    $pendingReply = app(SendAiMessageAction::class)($conversation, $user, 'How is auth wired?');

    expect($pendingReply->role)->toBe(AiMessageRole::Assistant)
        ->and($pendingReply->status)->toBe(AiMessageStatus::Pending)
        ->and($pendingReply->companion_device_id)->toBe($device->id)
        ->and($pendingReply->device_label)->toBe('Studio-Mac');

    Queue::assertNotPushed(GenerateAiReplyJob::class);

    $job = CompanionJob::query()->where('companion_device_id', $device->id)->first();

    expect($job)->not->toBeNull()
        ->and($job->user_id)->toBe($user->id)
        ->and($job->type)->toBe(CompanionJobType::AskAgent)
        ->and($job->status)->toBe(CompanionJobStatus::Pending)
        ->and($job->payload)->toBe(['ai_message_id' => $pendingReply->id])
        ->and($job->expires_at->equalTo(now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS)))->toBeTrue();
});

it('enforces device guards on start, switch, send, and retry with BusinessRuleExceptions', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $otherUsersDevice = makeReadyAskDevice($otherUser, $project);
    $revokedDevice = CompanionDevice::factory()->for($owner)->revoked()->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);
    $offlineDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS + 5),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);
    $unlinkedDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);
    $noAgyDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.0.0']],
    ]);

    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $otherUsersDevice))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $revokedDevice))
        ->toThrow(CompanionDeviceRevokedException::class);
    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $offlineDevice))
        ->toThrow(CompanionDeviceOfflineException::class);
    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $unlinkedDevice))
        ->toThrow(ProjectNotLinkedToDeviceException::class);
    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $noAgyDevice))
        ->toThrow(CompanionAgentMissingException::class);

    // Send fails when an already-selected device subsequently goes offline, unlinks, or loses Antigravity.
    $readyDevice = makeReadyAskDevice($owner, $project);
    $conversation = app(StartAiConversationAction::class)($owner, $project, $readyDevice);

    $readyDevice->update(['linked_project_ids' => []]);
    expect(fn () => app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Question?'))
        ->toThrow(ProjectNotLinkedToDeviceException::class);

    $readyDevice->update(['linked_project_ids' => [$project->id], 'agents' => []]);
    expect(fn () => app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Question?'))
        ->toThrow(CompanionAgentMissingException::class);

    $readyDevice->update([
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        'last_seen_at' => now()->subMinutes(5),
    ]);
    expect(fn () => app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Question?'))
        ->toThrow(CompanionDeviceOfflineException::class);
});

it('allows one ask at a time per device alongside an active agent run and blocks a second concurrent ask', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyAskDevice($owner, $project);

    // Device has an active AgentRun: Ask must still succeed.
    app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);

    $conversationA = app(StartAiConversationAction::class)($owner, $project, $device);
    $conversationB = app(StartAiConversationAction::class)($owner, $project, $device);

    $firstAsk = app(SendAiMessageAction::class)($conversationA, $owner, 'First question');
    expect($firstAsk->status)->toBe(AiMessageStatus::Pending);

    // Second concurrent Ask on the same device is rejected.
    expect(fn () => app(SendAiMessageAction::class)($conversationB, $owner, 'Second concurrent question'))
        ->toThrow(DeviceAlreadyHasActiveAskException::class);
});

it('switches source between messages while keeping exactly one source active and blocking switches while pending', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $otherConnection = AiConnection::factory()->create(['user_id' => $otherUser->id]);
    $device = makeReadyAskDevice($owner, $project);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $connection);
    expect($conversation->ai_connection_id)->toBe($connection->id)
        ->and($conversation->companion_device_id)->toBeNull();

    // Switch to computer device.
    $switchedToDevice = app(SwitchAiConversationSourceAction::class)($conversation, $owner, $device);
    expect($switchedToDevice->companion_device_id)->toBe($device->id)
        ->and($switchedToDevice->ai_connection_id)->toBeNull();

    $pending = app(SendAiMessageAction::class)($switchedToDevice, $owner, 'Ask local');

    // Cannot switch while a reply is pending.
    expect(fn () => app(SwitchAiConversationSourceAction::class)($switchedToDevice->fresh(), $owner, $connection))
        ->toThrow(AiReplyPendingException::class);

    // Cannot switch to another user's connection.
    $pending->markCompleted('Done', AiMessage::ANTIGRAVITY_MODEL_LABEL);
    expect(fn () => app(SwitchAiConversationSourceAction::class)($switchedToDevice->fresh(), $owner, $otherConnection))
        ->toThrow(AuthorizationException::class);

    // Switch back to API connection between messages.
    $switchedToApi = app(SwitchAiConversationSourceAction::class)($switchedToDevice->fresh(), $owner, $connection);
    expect($switchedToApi->ai_connection_id)->toBe($connection->id)
        ->and($switchedToApi->companion_device_id)->toBeNull();

    app(SendAiMessageAction::class)($switchedToApi, $owner, 'Ask cloud');
    Queue::assertPushed(GenerateAiReplyJob::class, 1);
});

it('expires timed-out or offline computer-source pending messages via companion:expire-runs and supports retry', function () {
    Queue::fake();
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $onlineDevice = makeReadyAskDevice($owner, $project, 'Online-Mac');
    $offlineDevice = makeReadyAskDevice($owner, $project, 'Offline-Mac');

    $onlineConv = app(StartAiConversationAction::class)($owner, $project, $onlineDevice);
    $offlineConv = app(StartAiConversationAction::class)($owner, $project, $offlineDevice);
    $apiConv = app(StartAiConversationAction::class)($owner, $project, $connection);

    $freshAsk = app(SendAiMessageAction::class)($onlineConv, $owner, 'Still running');
    $offlineAsk = app(SendAiMessageAction::class)($offlineConv, $owner, 'Device disconnects');
    $apiPending = app(SendAiMessageAction::class)($apiConv, $owner, 'Cloud pending');

    $offlineJob = CompanionJob::query()
        ->where('companion_device_id', $offlineDevice->id)
        ->where('type', CompanionJobType::AskAgent)
        ->firstOrFail();

    // Travel past ONLINE_WINDOW_SECONDS, heartbeat only onlineDevice.
    $this->travel(CompanionDevice::ONLINE_WINDOW_SECONDS + 2)->seconds();
    $onlineDevice->recordHeartbeat('0.3.0', [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']]);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($freshAsk->fresh()->status)->toBe(AiMessageStatus::Pending)
        ->and($apiPending->fresh()->status)->toBe(AiMessageStatus::Pending)
        ->and($offlineAsk->fresh()->status)->toBe(AiMessageStatus::Failed)
        ->and($offlineAsk->fresh()->error)->toBe(AiMessage::OFFLINE_FAILURE_REASON)
        ->and($offlineJob->fresh()->status)->toBe(CompanionJobStatus::Failed);

    // Travel past COMPANION_TIMEOUT_MINUTES while keeping onlineDevice online -> freshAsk times out.
    $this->travel(AiMessage::COMPANION_TIMEOUT_MINUTES + 1)->minutes();
    $onlineDevice->recordHeartbeat('0.3.0', [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']]);

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($freshAsk->fresh()->status)->toBe(AiMessageStatus::Failed)
        ->and($freshAsk->fresh()->error)->toBe(AiMessage::TIMEOUT_FAILURE_REASON)
        ->and($apiPending->fresh()->status)->toBe(AiMessageStatus::Pending);

    // Retry on computer-source failed message creates a new AskAgent job and resets state.
    $freshAsk->update(['files_read' => ['README.md'], 'usage' => ['input_tokens' => 10]]);
    $retried = app(RetryAiReplyAction::class)($freshAsk->fresh(), $owner);

    expect($retried->status)->toBe(AiMessageStatus::Pending)
        ->and($retried->error)->toBeNull()
        ->and($retried->files_read)->toBeNull()
        ->and($retried->usage)->toBeNull();

    $askJobsForFresh = CompanionJob::query()
        ->where('companion_device_id', $onlineDevice->id)
        ->where('type', CompanionJobType::AskAgent)
        ->get();

    expect($askJobsForFresh)->toHaveCount(2);
    Queue::assertPushed(GenerateAiReplyJob::class, 1); // Only the original $apiPending dispatch.
});
