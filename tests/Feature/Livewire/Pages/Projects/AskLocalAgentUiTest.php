<?php

use App\Enums\AgentAuthStatus;
use App\Enums\AgentKind;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobType;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

it('lists only ready own devices, disabled offline or unlinked devices, and own API connections in the source selector', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $readyDevice = CompanionDevice::factory()->for($owner)->create([
        'name' => 'MacBook-Pro',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    CompanionDevice::factory()->for($owner)->create([
        'name' => 'Work-Linux',
        'last_seen_at' => now()->subMinutes(10),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    CompanionDevice::factory()->for($owner)->create([
        'name' => 'Unlinked-Desktop',
        'last_seen_at' => now(),
        'linked_project_ids' => [],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    CompanionDevice::factory()->for($owner)->revoked()->create([
        'name' => 'Revoked-Laptop',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    CompanionDevice::factory()->for($otherUser)->create([
        'name' => 'Intruder-Mac',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $connection = AiConnection::factory()->default()->create([
        'user_id' => $owner->id,
        'label' => 'Primary OpenRouter',
        'model' => 'deepseek/deepseek-r1:free',
    ]);

    AiConnection::factory()->create([
        'user_id' => $otherUser->id,
        'label' => 'Other User Connection',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSee('Your computer')
        ->assertSee('Antigravity · '.$readyDevice->name)
        ->assertSee('Reads your linked repo · read-only')
        ->assertSee('Work-Linux')
        ->assertSee('Unlinked-Desktop')
        ->assertSee('Offline')
        ->assertSee('API connections')
        ->assertSee($connection->displayName())
        ->assertDontSee('Revoked-Laptop')
        ->assertDontSee('Intruder-Mac')
        ->assertDontSee('Other User Connection');

    $snapshotJson = json_encode($component->snapshot);
    expect($snapshotJson)
        ->not->toContain('token_hash')
        ->not->toContain('api_key')
        ->not->toContain('aiConnection');
});

it('allows asking with a ready device even when the user has no API connections', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Home-Rig',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSeeHtml('data-test="ask-composer"')
        ->assertSee('Antigravity · Home-Rig');

    $component->set('draft', 'Where are companion jobs created?')
        ->call('sendMessage')
        ->assertHasNoErrors();

    $conversation = AiConversation::query()->where('user_id', $owner->id)->firstOrFail();
    $pending = $conversation->messages()->where('status', AiMessageStatus::Pending->value)->firstOrFail();
    $job = CompanionJob::query()->where('companion_device_id', $device->id)->firstOrFail();

    expect($conversation->companion_device_id)->toBe($device->id)
        ->and($conversation->ai_connection_id)->toBeNull()
        ->and($pending->device_label)->toBe('Home-Rig')
        ->and($job->type)->toBe(CompanionJobType::AskAgent)
        ->and($job->payload)->toBe(['ai_message_id' => $pending->id]);

    Queue::assertNotPushed(GenerateAiReplyJob::class);

    $component->assertSeeHtml('wire:poll')
        ->assertSee('Antigravity on Home-Rig');

    // Streaming partial content shows while still pending.
    $pending->update(['content' => 'In `StartAgentRunAction`']);

    $component->call('$refresh')
        ->assertSeeHtml('wire:poll')
        ->assertSee('In')
        ->assertSee('StartAgentRunAction');
});

it('displays Antigravity on device label, collapsible Read N files list, and supports switching source and retry', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $connection = AiConnection::factory()->default()->create([
        'user_id' => $owner->id,
        'label' => 'Cloud Default',
    ]);
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'MacBook-Pro',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
        'ai_connection_id' => null,
        'title' => 'Local architecture',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Summarize Task model',
    ]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Task model lives in `app/Models/Task.php`.',
        'model' => AiMessage::ANTIGRAVITY_MODEL_LABEL,
        'device_label' => 'MacBook-Pro',
        'files_read' => ['app/Models/Task.php', 'routes/web.php'],
    ]);
    $failed = AiMessage::factory()->failed('Companion device went offline.')->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'device_label' => 'MacBook-Pro',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('Antigravity on MacBook-Pro')
        ->assertSee('Read 2 files')
        ->assertSee('app/Models/Task.php')
        ->assertSee('routes/web.php')
        ->assertSee('Companion device went offline.');

    // Retry creates a new AskAgent job instead of dispatching GenerateAiReplyJob.
    $component->call('retryReply', $failed->id)
        ->assertHasNoErrors()
        ->assertSeeHtml('wire:poll');

    Queue::assertNotPushed(GenerateAiReplyJob::class);
    expect(CompanionJob::query()->where('type', CompanionJobType::AskAgent)->count())->toBe(1);

    // Mark reply completed, then switch source to API connection.
    $failed->fresh()->markCompleted('Recovered answer', AiMessage::ANTIGRAVITY_MODEL_LABEL);
    $component->call('$refresh')
        ->call('selectSource', 'connection:'.$connection->id)
        ->assertHasNoErrors();

    expect($conversation->fresh()->ai_connection_id)->toBe($connection->id)
        ->and($conversation->fresh()->companion_device_id)->toBeNull();
});

it('shows BusinessRuleException in composer when sending to a device that went offline', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Going-Offline',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project]);

    // Simulate device going offline right before submit.
    $device->update(['last_seen_at' => now()->subMinutes(5)]);

    $component->set('draft', 'Can you answer this?')
        ->call('sendMessage')
        ->assertHasErrors(['draft']);
});

it('shows only the active device models with Default tag, effort control only for multi-effort families, and persists choice', function () {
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
                    ['id' => 'gemini-4-neon-medium', 'name' => 'Gemini 4 Neon (Medium)'],
                    ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
                    ['id' => 'claude-sonnet-4', 'name' => 'Claude Sonnet 4'],
                ],
            ],
        ],
    ]);

    CompanionDevice::factory()->for($owner)->create([
        'name' => 'Other-Desktop',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        'agent_models' => [
            CompanionAgentCli::Antigravity->value => [
                'current_model_id' => 'other-device-only-model',
                'models' => [
                    ['id' => 'other-device-only-model', 'name' => 'Other Device Only'],
                ],
            ],
        ],
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->call('selectSource', 'device:'.$deviceA->id)
        ->assertSeeHtml('data-test="ask-model-selector"')
        ->assertDontSeeHtml('@js(')
        ->assertSee('Gemini 4 Neon')
        ->assertSee('Claude Sonnet 4')
        ->assertSee('Default')
        ->assertDontSee('Other Device Only')
        ->assertSeeHtml('data-test="ask-effort-selector"')
        ->assertSee('Low')
        ->assertSee('Medium')
        ->assertSee('High');

    // Selecting a single-option family hides the effort segmented control.
    $component->call('selectAgentModelFamily', 'Claude Sonnet 4')
        ->assertDontSeeHtml('data-test="ask-effort-selector"');

    // Switching back to Gemini 4 Neon and picking Low persists on send.
    $component->call('selectAgentModelFamily', 'Gemini 4 Neon')
        ->assertSeeHtml('data-test="ask-effort-selector"')
        ->call('selectAgentModel', 'gemini-4-neon-low')
        ->set('draft', 'Check model selection')
        ->call('sendMessage')
        ->assertHasNoErrors();

    $conversation = AiConversation::query()->where('user_id', $owner->id)->firstOrFail();
    $job = CompanionJob::query()->where('companion_device_id', $deviceA->id)->firstOrFail();

    expect($conversation->agent_model_id)->toBe('gemini-4-neon-low')
        ->and($job->payload['model_id'] ?? null)->toBe('gemini-4-neon-low');

    // Stale model shows fallback note on send.
    $pending = $conversation->messages()->where('status', AiMessageStatus::Pending->value)->firstOrFail();
    $pending->markCompleted('Done', 'gemini-4-neon-low');

    $deviceA->recordHeartbeat('0.5.0', [
        [
            'name' => CompanionAgentCli::Antigravity->value,
            'version' => '1.5.20',
            'current_model_id' => 'gemini-4-neon-high',
            'models' => [
                ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
            ],
        ],
    ]);

    $component->call('$refresh')
        ->assertSeeHtml('data-test="stale-model-note"')
        ->set('draft', 'Next question after model disappeared')
        ->call('sendMessage')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="stale-model-note"');

    expect($conversation->fresh()->agent_model_id)->toBeNull();
});

it('displays formatted model header label and collapsed owner-only timing details', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $device = CompanionDevice::factory()->for($owner)->create([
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

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'How fast?',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Fast enough.',
        'model' => 'gemini-4-neon-low',
        'device_label' => 'MacBook-Pro',
        'pickup_ms' => 1200,
        'setup_ms' => 2800,
        'answer_ms' => 15400,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('Antigravity · Gemini 4 Neon (Low) on MacBook-Pro')
        ->assertSeeHtml('<details')
        ->assertSeeHtml('data-test="ask-message-timings"')
        ->assertDontSeeHtml('data-test="ask-message-timings" open')
        ->assertSee('Pickup')
        ->assertSee('1.20 s')
        ->assertSee('Setup')
        ->assertSee('2.80 s')
        ->assertSee('Answer')
        ->assertSee('15.40 s');
});

it('does not list a Claude Code entry without the ask capability as an Ask source', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Only-No-Ask',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341'],
        ],
    ]);

    CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Empty-Caps',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => []],
        ],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertDontSee('Claude Code · Claude-Only-No-Ask')
        ->assertDontSee('Claude Code · Claude-Empty-Caps')
        ->assertDontSeeHtml("selectSource('device:");
});

it('lists a Claude Code entry with the ask capability under its own key and hides the model selector', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Dev-Laptop',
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

    $claudeKey = 'device:'.$device->id.':'.CompanionAgentCli::ClaudeCode->value;

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSee('Antigravity · Dev-Laptop')
        ->assertSee('Claude Code · Dev-Laptop')
        ->assertSeeHtml("selectSource('device:{$device->id}')")
        ->assertSeeHtml("selectSource('{$claudeKey}')")
        ->assertSeeHtml('data-test="ask-model-selector"')
        ->call('selectSource', $claudeKey)
        ->assertHasNoErrors()
        ->assertSet('selectedSource', $claudeKey)
        ->assertDontSeeHtml('data-test="ask-model-selector"');

    $component->set('draft', 'Which CLI answers this?')
        ->call('sendMessage')
        ->assertHasNoErrors();

    $conversation = AiConversation::query()->where('user_id', $owner->id)->firstOrFail();
    $pending = $conversation->messages()->where('status', AiMessageStatus::Pending->value)->firstOrFail();
    $job = CompanionJob::query()->where('companion_device_id', $device->id)->firstOrFail();

    expect($conversation->companion_device_id)->toBe($device->id)
        ->and($conversation->companion_agent)->toBe(CompanionAgentCli::ClaudeCode->value)
        ->and($conversation->agent_model_id)->toBeNull()
        ->and($job->payload)->toBe([
            'ai_message_id' => $pending->id,
            'agent' => CompanionAgentCli::ClaudeCode->value,
        ]);

    // Reloading the conversation preserves the Claude Code source and keeps the model selector hidden.
    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSet('selectedSource', $claudeKey)
        ->assertSee('Claude Code · Dev-Laptop')
        ->assertDontSeeHtml('data-test="ask-model-selector"');
});

it('still lists an Antigravity entry without a capabilities key as an Ask source', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Legacy-Companion',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSee('Antigravity · Legacy-Companion')
        ->assertSeeHtml("selectSource('device:{$device->id}')");
});

it('shows the Claude Code effort selector, keeps the chosen effort for the next ask, and hides it for Antigravity', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Effort-UI',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
        ],
        'agent_models' => [
            CompanionAgentCli::ClaudeCode->value => [
                'current_model_id' => 'opus',
                'models' => [['id' => 'opus', 'name' => 'Opus 5.5']],
                'current_effort_id' => 'medium',
                'efforts' => [
                    ['id' => 'low', 'name' => 'Low'],
                    ['id' => 'medium', 'name' => 'Medium'],
                    ['id' => 'high', 'name' => 'High'],
                ],
            ],
        ],
    ]);

    $claudeKey = 'device:'.$device->id.':'.CompanionAgentCli::ClaudeCode->value;

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->call('selectSource', $claudeKey)
        ->assertSeeHtml('data-test="ask-claude-effort-selector"')
        ->call('selectAgentEffort', 'high')
        ->assertSet('selectedEffortId', 'high')
        ->assertSee('High');

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->call('selectSource', 'device:'.$device->id)
        ->assertDontSeeHtml('data-test="ask-claude-effort-selector"');
});

it('shows a flat model selector for Claude Code, keeps the chosen model in the next ask payload', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Claude-Model-UI',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
        ],
        'agent_models' => [
            CompanionAgentCli::ClaudeCode->value => [
                'current_model_id' => 'default',
                'models' => [
                    ['id' => 'default', 'name' => 'Default (recommended)'],
                    ['id' => 'haiku', 'name' => 'Haiku 5.5'],
                ],
            ],
        ],
    ]);

    $claudeKey = 'device:'.$device->id.':'.CompanionAgentCli::ClaudeCode->value;

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->call('selectSource', $claudeKey)
        ->assertSeeHtml('data-test="ask-model-selector"')
        ->call('selectAgentModelFamily', 'Haiku 5.5')
        ->assertSet('selectedModelId', 'haiku')
        ->set('draft', 'Usa el modelo Haiku')
        ->call('sendMessage')
        ->assertHasNoErrors();

    $job = CompanionJob::query()->latest('id')->firstOrFail();

    expect($job->payload)->toMatchArray(['agent' => CompanionAgentCli::ClaudeCode->value, 'model_id' => 'haiku']);
});

it('displays Claude Code header label for assistant messages in a claude-code conversation', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'MacBook-Pro',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'capabilities' => ['ask']],
        ],
        'agent_models' => [
            CompanionAgentCli::ClaudeCode->value => [
                'current_model_id' => 'haiku',
                'models' => [
                    ['id' => 'haiku', 'name' => 'Haiku 5.5'],
                ],
            ],
        ],
    ]);

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
        'companion_agent' => AgentKind::ClaudeCode->value,
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Check Claude Code header',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Answer from Haiku.',
        'model' => 'haiku',
        'device_label' => 'MacBook-Pro',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => '',
        'model' => null,
        'device_label' => 'MacBook-Pro',
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('Claude Code · Haiku 5.5 on MacBook-Pro')
        ->assertSee('Claude Code on MacBook-Pro')
        ->assertDontSee('Antigravity on MacBook-Pro');
});

it('shows Not signed in with reason and disables Ask when an agent is signed_out', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'Codex-Laptop',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
            [
                'name' => CompanionAgentCli::Codex->value,
                'version' => '0.177.4',
                'capabilities' => ['ask'],
                'auth_status' => 'signed_out',
            ],
        ],
    ]);

    $codexKey = 'device:'.$device->id.':'.CompanionAgentCli::Codex->value;

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSee('Antigravity · Codex-Laptop')
        ->assertSee('Codex · Codex-Laptop')
        ->assertSee('Not signed in')
        ->assertSee(AgentAuthStatus::SignedOut->blockedReason('Codex'))
        ->assertDontSeeHtml("selectSource('{$codexKey}')")
        ->call('selectSource', $codexKey)
        ->assertHasErrors(['draft'])
        ->assertSet('selectedSource', 'device:'.$device->id);

    // If an existing conversation targets a now-signed-out agent, Ask disables Send and refuses submitting.
    $signedOutConversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
        'companion_agent' => AgentKind::Codex->value,
    ]);

    $existingComponent = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $signedOutConversation])
        ->assertSee('Not signed in')
        ->assertSee(AgentAuthStatus::SignedOut->blockedReason('Codex'));

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$existingComponent->html());
    $xpath = new DOMXPath($dom);
    $sendButton = $xpath->query('//button[@data-test="send-ask-message"]')->item(0);

    expect($sendButton?->hasAttribute('disabled'))->toBeTrue();

    $existingComponent->set('draft', 'Try sending to signed out Codex')
        ->call('sendMessage')
        ->assertHasErrors(['draft']);

    expect(CompanionJob::query()->count())->toBe(0);
});
