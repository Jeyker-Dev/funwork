<?php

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
