<?php

use App\Actions\AiConversations\RetryAiReplyAction;
use App\Actions\AiConversations\SelectAiConversationEffortAction;
use App\Actions\AiConversations\SelectAiConversationModelAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\AiConversations\SwitchAiConversationSourceAction;
use App\Actions\Companion\CreateAskAgentJobAction;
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
use App\Exceptions\Companion\CompanionAgentSignedOutException;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Exceptions\Companion\DeviceAlreadyHasActiveAskException;
use App\Exceptions\Companion\InvalidAgentEffortException;
use App\Exceptions\Companion\InvalidAgentModelException;
use App\Exceptions\Companion\ProjectNotLinkedToDeviceException;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiConversation;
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

it('sends the agent CLI in the AskAgent payload only when one is given', function () {
    Queue::fake();
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $device = CompanionDevice::factory()
        ->for($user)
        ->create([
            'name' => 'Studio-Mac',
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [
                ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
                ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
            ],
        ]);

    $conversation = app(StartAiConversationAction::class)($user, $project, $device);
    $pendingReply = app(SendAiMessageAction::class)($conversation, $user, 'Which CLI answers?');

    $job = app(CreateAskAgentJobAction::class)(
        $user,
        $project,
        $device,
        $pendingReply,
        null,
        'claude-code',
    );

    expect($job->payload)->toBe(['ai_message_id' => $pendingReply->id, 'agent' => 'claude-code']);

    $withoutAgent = app(CreateAskAgentJobAction::class)($user, $project, $device, $pendingReply);

    expect($withoutAgent->payload)->toBe(['ai_message_id' => $pendingReply->id]);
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

it('persists chosen agent_model_id, carries model_id in job payload, rejects other devices models, and falls back to default when stale', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $deviceA = CompanionDevice::factory()->for($owner)->create([
        'name' => 'MacBook-Pro',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        'agent_models' => [
            CompanionAgentCli::Antigravity->value => [
                'current_model_id' => 'gemini-4-neon-high',
                'models' => [
                    ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
                    ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
                ],
            ],
        ],
    ]);

    $deviceB = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Linux-Box',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        'agent_models' => [
            CompanionAgentCli::Antigravity->value => [
                'current_model_id' => 'claude-sonnet-4',
                'models' => [
                    ['id' => 'claude-sonnet-4', 'name' => 'Claude Sonnet 4'],
                ],
            ],
        ],
    ]);

    // Starting with another device's model is rejected.
    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $deviceA, 'claude-sonnet-4'))
        ->toThrow(InvalidAgentModelException::class);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $deviceA, 'gemini-4-neon-low');
    expect($conversation->agent_model_id)->toBe('gemini-4-neon-low');

    // Selecting another device's model on an existing conversation is rejected.
    expect(fn () => app(SelectAiConversationModelAction::class)($conversation, $owner, 'claude-sonnet-4'))
        ->toThrow(InvalidAgentModelException::class);

    // Sending carries chosen model_id in ids-only AskAgent payload.
    $replyOne = app(SendAiMessageAction::class)($conversation, $user = $owner, 'First question');
    $jobOne = CompanionJob::query()->where('payload->ai_message_id', $replyOne->id)->firstOrFail();

    expect($jobOne->payload)->toBe([
        'ai_message_id' => $replyOne->id,
        'model_id' => 'gemini-4-neon-low',
    ]);

    $replyOne->markCompleted('Done', 'gemini-4-neon-low');

    // Changing model between messages works, and switching device clears agent_model_id.
    $updatedConversation = app(SelectAiConversationModelAction::class)($conversation->fresh(), $owner, 'gemini-4-neon-high');
    expect($updatedConversation->agent_model_id)->toBe('gemini-4-neon-high');

    // Device removes gemini-4-neon-high in a newer heartbeat -> stale choice falls back to default on send.
    $deviceA->recordHeartbeat('0.5.0', [
        [
            'name' => CompanionAgentCli::Antigravity->value,
            'version' => '1.5.20',
            'current_model_id' => 'gemini-4-neon-low',
            'models' => [
                ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
            ],
        ],
    ]);

    $replyTwo = app(SendAiMessageAction::class)($updatedConversation->fresh(), $owner, 'Second question');
    $jobTwo = CompanionJob::query()->where('payload->ai_message_id', $replyTwo->id)->firstOrFail();

    expect($updatedConversation->fresh()->agent_model_id)->toBeNull()
        ->and($jobTwo->payload)->toBe([
            'ai_message_id' => $replyTwo->id,
            'model_id' => 'gemini-4-neon-low',
        ]);

    $replyTwo->markCompleted('Done', 'gemini-4-neon-low');

    // Switching to another device clears agent_model_id.
    $conversationOnA = app(SelectAiConversationModelAction::class)($updatedConversation->fresh(), $owner, 'gemini-4-neon-low');
    $switchedToB = app(SwitchAiConversationSourceAction::class)($conversationOnA, $owner, $deviceB);
    expect($switchedToB->companion_device_id)->toBe($deviceB->id)
        ->and($switchedToB->agent_model_id)->toBeNull();
});

it('sends agent claude-code and omits model_id in the AskAgent job payload for a claude-code conversation', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Only-Mac',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
        ],
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device, null, AgentKind::ClaudeCode);

    expect($conversation->companion_agent)->toBe(CompanionAgentCli::ClaudeCode->value);

    $pendingReply = app(SendAiMessageAction::class)($conversation, $owner, 'Use Claude Code');
    $job = CompanionJob::query()->where('payload->ai_message_id', $pendingReply->id)->firstOrFail();

    expect($job->payload)->toBe([
        'ai_message_id' => $pendingReply->id,
        'agent' => CompanionAgentCli::ClaudeCode->value,
    ])
        ->and($job->payload)->not->toHaveKey('model_id');
});

it('keeps the exact existing AskAgent job payload without agent for an Antigravity conversation', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Agy-Mac',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
        ],
        'agent_models' => [
            CompanionAgentCli::Antigravity->value => [
                'current_model_id' => 'gemini-4-neon-high',
                'models' => [
                    ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
                ],
            ],
        ],
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device, null, AgentKind::Antigravity);

    expect($conversation->companion_agent)->toBeNull();

    $pendingReply = app(SendAiMessageAction::class)($conversation, $owner, 'Use Antigravity');
    $job = CompanionJob::query()->where('payload->ai_message_id', $pendingReply->id)->firstOrFail();

    expect($job->payload)->toBe([
        'ai_message_id' => $pendingReply->id,
        'model_id' => 'gemini-4-neon-high',
    ])
        ->and($job->payload)->not->toHaveKey('agent');
});

it('rejects a claude-code ask to a device without the ask capability for claude-code before creating a job', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Detected-No-Ask',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341'],
        ],
    ]);

    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $device, null, AgentKind::ClaudeCode))
        ->toThrow(CompanionAgentMissingException::class);

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
        'companion_agent' => CompanionAgentCli::ClaudeCode->value,
    ]);

    $pendingReply = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => '',
    ]);

    expect(fn () => app(CreateAskAgentJobAction::class)(
        $owner,
        $project,
        $device,
        $pendingReply,
        null,
        CompanionAgentCli::ClaudeCode->value,
    ))->toThrow(CompanionAgentMissingException::class);

    expect(CompanionJob::query()->count())->toBe(0);
});

it('persists the chosen Claude Code effort, sends effort_id in the job payload, and rejects efforts the device does not report', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Effort-Mac',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
        ],
        'agent_models' => [
            CompanionAgentCli::ClaudeCode->value => [
                'current_model_id' => 'opus',
                'models' => [['id' => 'opus', 'name' => 'Opus 5.5']],
                'current_effort_id' => 'medium',
                'efforts' => [
                    ['id' => 'medium', 'name' => 'Medium'],
                    ['id' => 'high', 'name' => 'High'],
                ],
            ],
        ],
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device, null, AgentKind::ClaudeCode, 'high');

    expect($conversation->agent_effort_id)->toBe('high');

    app(SelectAiConversationEffortAction::class)($conversation, $owner, 'medium');

    expect($conversation->fresh()->agent_effort_id)->toBe('medium');

    expect(fn () => app(SelectAiConversationEffortAction::class)($conversation->fresh(), $owner, 'max'))
        ->toThrow(InvalidAgentEffortException::class);

    $pendingReply = app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Use Claude Code');
    $job = CompanionJob::query()->where('payload->ai_message_id', $pendingReply->id)->firstOrFail();

    expect($job->payload)->toMatchArray(['agent' => CompanionAgentCli::ClaudeCode->value, 'effort_id' => 'medium']);
});

it('sends agent codex with model_id and no effort_id in the AskAgent job payload and requires ask capability', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $deviceWithoutAsk = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Codex-No-Ask',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4'],
        ],
    ]);

    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $deviceWithoutAsk, null, AgentKind::Codex))
        ->toThrow(CompanionAgentMissingException::class);

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Codex-Ask-Box',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'capabilities' => ['ask']],
        ],
        'agent_models' => [
            CompanionAgentCli::Codex->value => [
                'current_model_id' => 'gpt-5-codex',
                'models' => [
                    ['id' => 'gpt-5-codex', 'name' => 'GPT-5 Codex'],
                    ['id' => 'o3', 'name' => 'o3'],
                ],
            ],
        ],
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device, 'o3', AgentKind::Codex);

    expect($conversation->companion_agent)->toBe(CompanionAgentCli::Codex->value)
        ->and($conversation->agent_model_id)->toBe('o3')
        ->and($conversation->agent_effort_id)->toBeNull();

    $pendingReply = app(SendAiMessageAction::class)($conversation, $owner, 'Use Codex');
    $job = CompanionJob::query()->where('payload->ai_message_id', $pendingReply->id)->firstOrFail();

    expect($job->payload)->toBe([
        'ai_message_id' => $pendingReply->id,
        'model_id' => 'o3',
        'agent' => CompanionAgentCli::Codex->value,
    ])
        ->and($job->payload)->not->toHaveKey('effort_id');
});

it('refuses starting or queueing Ask for a signed_out agent and creates no conversation or job', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Codex-Signed-Out',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            [
                'name' => CompanionAgentCli::Codex->value,
                'version' => '0.177.4',
                'capabilities' => ['ask'],
                'auth_status' => 'signed_out',
            ],
        ],
    ]);

    expect(fn () => app(StartAiConversationAction::class)($owner, $project, $device, null, AgentKind::Codex))
        ->toThrow(CompanionAgentSignedOutException::class);

    // Auto-selecting a fallback device skips signed-out agents.
    expect(fn () => app(StartAiConversationAction::class)($owner, $project))
        ->toThrow(MissingAiConnectionException::class);

    expect(AiConversation::query()->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(0);

    // An existing conversation also refuses sending once the agent reports signed_out.
    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
        'companion_agent' => AgentKind::Codex->value,
    ]);

    expect(fn () => app(SendAiMessageAction::class)($conversation, $owner, 'Hello?'))
        ->toThrow(CompanionAgentSignedOutException::class);

    expect(CompanionJob::query()->count())->toBe(0);
});
