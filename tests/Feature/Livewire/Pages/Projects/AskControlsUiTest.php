<?php

use App\Enums\AgentPermissionStatus;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Events\AskPermissionDecided;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

it('shows Stop in composer while pending, cancels preserving partial text with Stopped label, and re-enables sending', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Explain the architecture',
    ]);

    $pending = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => 'Partial explanation here',
        'device_label' => 'MacBook-Pro',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="stop-ask-message"')
        ->assertDontSeeHtml('data-test="send-ask-message"')
        ->assertSee('Partial explanation here');

    $component->call('cancelReply')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="stop-ask-message"')
        ->assertSeeHtml('data-test="send-ask-message"')
        ->assertSeeHtml('data-test="ask-message-stopped-'.$pending->id.'"')
        ->assertSee('Stopped')
        ->assertSee('Partial explanation here');

    expect($pending->fresh()->status)->toBe(AiMessageStatus::Cancelled);
});

it('keeps the Stop button visible while pending even if the device goes offline mid-reply', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'MacBook-Pro',
        'last_seen_at' => now()->subMinutes(10),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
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
        'content' => 'Question',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => '',
        'device_label' => 'MacBook-Pro',
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="stop-ask-message"');
});

it('renders inline approval cards inside the streaming answer and records Allow/Deny decisions', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Run tests and inspect memory',
    ]);

    $pending = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => 'Let me run the suite first.',
        'device_label' => 'MacBook-Pro',
    ]);

    $commandPermission = AiMessagePermission::factory()->for($pending, 'aiMessage')->create([
        'acp_request_id' => 'tc-1',
        'title' => 'php artisan test --compact',
        'kind' => 'execute',
    ]);

    $mcpPermission = AiMessagePermission::factory()->for($pending, 'aiMessage')->create([
        'acp_request_id' => 'tc-2',
        'title' => 'MCP · engram · mem_search',
        'kind' => 'execute',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-permission-'.$commandPermission->id.'"')
        ->assertSee('php artisan test --compact')
        ->assertSee('MCP · engram · mem_search')
        ->assertSee('Runs in your linked repository on MacBook-Pro')
        ->assertSeeHtml('data-test="allow-ask-permission-'.$commandPermission->id.'"')
        ->assertSeeHtml('data-test="deny-ask-permission-'.$commandPermission->id.'"');

    $component->call('approvePermission', $commandPermission->id)
        ->assertHasNoErrors();

    $component->call('denyPermission', $mcpPermission->id)
        ->assertHasNoErrors();

    expect($commandPermission->fresh()->status)->toBe(AgentPermissionStatus::Allowed)
        ->and($mcpPermission->fresh()->status)->toBe(AgentPermissionStatus::Denied);
});

it('renders collapsed Tools used groups for files, skills, MCP calls, and commands', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'What conventions apply?',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Follow clean-code rules.',
        'model' => 'gemini-4-neon-high',
        'device_label' => 'MacBook-Pro',
        'files_read' => ['.agents/skills/clean-code/SKILL.md', 'app/Models/Task.php'],
        'tools_used' => [
            'skills' => ['clean-code'],
            'mcp_calls' => [
                ['server' => 'engram', 'tool' => 'mem_search', 'outcome' => 'allowed'],
            ],
            'commands' => [
                ['text' => 'php artisan test --compact', 'outcome' => 'denied'],
            ],
        ],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-tools-used"')
        ->assertDontSeeHtml('data-test="ask-tools-used" open')
        ->assertSee('Tools used')
        ->assertSee('clean-code')
        ->assertSee('engram · mem_search')
        ->assertSee('php artisan test --compact')
        ->assertSee('app/Models/Task.php');
});

it('shows Regenerate only on latest assistant message and Edit only on latest user question', function () {
    Queue::fake();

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

    $user1 = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'First question',
    ]);
    $assistant1 = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'First answer',
        'device_label' => 'MacBook-Pro',
    ]);
    $user2 = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Second question',
    ]);
    $assistant2 = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'Second answer',
        'device_label' => 'MacBook-Pro',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml('data-test="edit-user-message-'.$user1->id.'"')
        ->assertSeeHtml('data-test="edit-user-message-'.$user2->id.'"')
        ->assertDontSeeHtml('data-test="regenerate-ai-reply-'.$assistant1->id.'"')
        ->assertSeeHtml('data-test="regenerate-ai-reply-'.$assistant2->id.'"');

    // Edit latest question inline and save.
    $component->call('startEditMessage', $user2->id)
        ->assertSet('editingMessageId', $user2->id)
        ->set('editingDraft', 'Second question edited')
        ->call('saveEditedMessage')
        ->assertHasNoErrors()
        ->assertSee('Second question edited')
        ->assertDontSee('Second answer')
        ->assertSeeHtml('wire:poll');

    expect($user2->fresh()->content)->toBe('Second question edited')
        ->and(AiMessage::query()->find($assistant2->id))->toBeNull();

    // Complete new reply, switch model, and regenerate.
    $newPending = $conversation->messages()->where('status', AiMessageStatus::Pending->value)->firstOrFail();
    $newPending->markCompleted('Answer to edited question', 'gemini-4-neon-high');

    $component->call('$refresh')
        ->call('selectAgentModel', 'gemini-4-neon-low')
        ->call('regenerateReply', $newPending->id)
        ->assertHasNoErrors()
        ->assertSeeHtml('wire:poll');

    expect($newPending->fresh()->status)->toBe(AiMessageStatus::Pending);
});

it('locks decided ask approval cards in the UI and rejects a second decision on the server without re-broadcasting', function () {
    Event::fake([AskPermissionDecided::class]);

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Run tests',
    ]);

    $pending = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => '',
        'device_label' => 'MacBook-Pro',
    ]);

    $permission = AiMessagePermission::factory()->for($pending, 'aiMessage')->create([
        'acp_request_id' => 'tc-double-1',
        'title' => 'php artisan test --compact',
        'kind' => 'execute',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('submitPermissionDecision('.$permission->id.', true)')
        ->assertSeeHtml('submitPermissionDecision('.$permission->id.', false)')
        ->assertSeeHtml('isPermissionLocked('.$permission->id.')')
        ->assertSeeHtml('data-test="ask-permission-status-allowed-'.$permission->id.'"');

    $component->call('approvePermission', $permission->id)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="ask-permission-'.$permission->id.'"')
        ->assertSee('Allowed');

    Event::assertDispatchedTimes(AskPermissionDecided::class, 1);

    $component->call('denyPermission', $permission->id)
        ->assertHasErrors(['permission']);

    expect($permission->fresh()->status)->toBe(AgentPermissionStatus::Allowed);
    Event::assertDispatchedTimes(AskPermissionDecided::class, 1);
});

it('renders Expired without enabled buttons for an expired pending permission and rejects late decisions', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Run tests',
    ]);

    $pending = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => '',
        'device_label' => 'MacBook-Pro',
    ]);

    $expiredPermission = AiMessagePermission::factory()->for($pending, 'aiMessage')->expired()->create([
        'acp_request_id' => 'tc-expired-1',
        'title' => 'php artisan test --compact',
        'kind' => 'execute',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('Expired')
        ->assertDontSee('Auto-deny in')
        ->assertDontSeeHtml('data-test="allow-ask-permission-'.$expiredPermission->id.'"')
        ->assertDontSeeHtml('data-test="deny-ask-permission-'.$expiredPermission->id.'"');

    $cardHtml = view('components.projects.ask.permission-card', [
        'permission' => $expiredPermission,
        'deviceName' => 'MacBook-Pro',
        'isOwner' => true,
    ])->render();

    expect($cardHtml)
        ->toContain('data-test="ask-permission-expired-'.$expiredPermission->id.'"')
        ->toContain('Expired')
        ->not->toContain('Auto-deny in')
        ->toMatch('/<button[^>]*disabled[^>]*data-test="deny-ask-permission-'.$expiredPermission->id.'"|<button[^>]*data-test="deny-ask-permission-'.$expiredPermission->id.'"[^>]*disabled/')
        ->toMatch('/<button[^>]*disabled[^>]*data-test="allow-ask-permission-'.$expiredPermission->id.'"|<button[^>]*data-test="allow-ask-permission-'.$expiredPermission->id.'"[^>]*disabled/');

    $component->call('approvePermission', $expiredPermission->id)
        ->assertHasErrors(['permission']);

    $component->call('denyPermission', $expiredPermission->id)
        ->assertHasErrors(['permission']);

    expect($expiredPermission->fresh()->status)->toBe(AgentPermissionStatus::Expired);
});

it('renders countdown, refresh-once expiry guard, and enabled buttons for active pending permissions while preserving decided state', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Run tests',
    ]);

    $pending = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => '',
        'device_label' => 'MacBook-Pro',
    ]);

    $activePermission = AiMessagePermission::factory()->for($pending, 'aiMessage')->create([
        'acp_request_id' => 'tc-active-1',
        'title' => 'php artisan test --compact',
        'kind' => 'execute',
        'expires_at' => now()->addMinutes(4),
    ]);

    $decidedAllowed = AiMessagePermission::factory()->for($pending, 'aiMessage')->create([
        'acp_request_id' => 'tc-decided-1',
        'title' => 'git status',
        'kind' => 'execute',
        'status' => AgentPermissionStatus::Allowed,
        'chosen_option_id' => 'allow',
        'decided_by' => $owner->id,
        'decided_at' => now()->subMinute(),
    ]);

    $decidedDenied = AiMessagePermission::factory()->for($pending, 'aiMessage')->expired()->create([
        'acp_request_id' => 'tc-decided-2',
        'title' => 'rm -rf tmp',
        'kind' => 'execute',
        'status' => AgentPermissionStatus::Denied,
        'chosen_option_id' => 'deny',
        'decided_by' => $owner->id,
        'decided_at' => now()->subMinutes(2),
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('Auto-deny in')
        ->assertSeeHtml('data-test="ask-permission-countdown-'.$activePermission->id.'"')
        ->assertSeeHtml('data-test="ask-permission-expired-'.$activePermission->id.'"')
        ->assertSeeHtml('expiredRefreshTriggered')
        ->assertSeeHtml('$wire.$refresh()')
        ->assertSeeHtml('isPermissionLocked('.$activePermission->id.') || isExpired()')
        ->assertSeeHtml('data-test="allow-ask-permission-'.$activePermission->id.'"')
        ->assertSeeHtml('data-test="deny-ask-permission-'.$activePermission->id.'"')
        ->assertDontSeeHtml('disabled="disabled" data-test="allow-ask-permission-'.$activePermission->id.'"')
        ->assertSee('Allowed')
        ->assertSee('Denied')
        ->assertDontSeeHtml('data-test="allow-ask-permission-'.$decidedAllowed->id.'"')
        ->assertDontSeeHtml('data-test="deny-ask-permission-'.$decidedDenied->id.'"');
});

/**
 * @return array{0: User, 1: Project, 2: AiConversation, 3: AiMessagePermission}
 */
function pendingAskPermissionWithFolder(?string $folder, string $command): array
{
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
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
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'List the files',
    ]);

    $pending = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'companion_device_id' => $device->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Pending,
        'content' => 'Looking around.',
        'device_label' => 'MacBook-Pro',
    ]);

    $permission = AiMessagePermission::factory()->for($pending, 'aiMessage')->create([
        'title' => $command,
        'kind' => 'execute',
        'folder' => $folder,
    ]);

    return [$owner, $project, $conversation, $permission];
}

it('shows the folder next to a command that runs outside the linked repository and still lets it be allowed', function () {
    [$owner, $project, $conversation, $permission] = pendingAskPermissionWithFolder(
        '/home/jeyker-dev/Work/keystone-companion',
        'find . -name "*.php"',
    );

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('find . -name "*.php"')
        ->assertSeeHtml('data-test="ask-permission-folder-'.$permission->id.'"')
        ->assertSee('/home/jeyker-dev/Work/keystone-companion')
        ->assertDontSee('Unknown folder')
        ->assertSeeHtml('data-test="allow-ask-permission-'.$permission->id.'"');

    $component->call('approvePermission', $permission->id)->assertHasNoErrors();

    expect($permission->fresh()->status)->toBe(AgentPermissionStatus::Allowed);
});

it('shows "Unknown folder" when the companion did not send a folder and still lets the command be allowed', function () {
    [$owner, $project, $conversation, $permission] = pendingAskPermissionWithFolder(null, 'ls -la');

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('ls -la')
        ->assertSeeHtml('data-test="ask-permission-folder-'.$permission->id.'"')
        ->assertSee('Unknown folder')
        ->assertSeeHtml('data-test="allow-ask-permission-'.$permission->id.'"');

    $component->call('approvePermission', $permission->id)->assertHasNoErrors();

    expect($permission->fresh()->status)->toBe(AgentPermissionStatus::Allowed);
});
