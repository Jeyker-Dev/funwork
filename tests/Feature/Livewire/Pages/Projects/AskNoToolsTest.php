<?php

use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\User;
use Livewire\Livewire;

it('shows "No tools" on an answer from a conversation without a companion device', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $connection = AiConnection::factory()->create(['user_id' => $owner->id]);

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'ai_connection_id' => $connection->id,
        'companion_device_id' => null,
    ]);

    $answer = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'A direct answer without tool access.',
        'tools_used' => null,
        'files_read' => null,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-no-tools-'.$answer->id.'"')
        ->assertSee('No tools');
});

it('does not show "No tools" on an answer from a companion conversation with no tool calls', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'linked_project_ids' => [$project->id],
    ]);

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'companion_device_id' => $device->id,
        'ai_connection_id' => null,
    ]);

    $answer = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'An answer that used no tools.',
        'tools_used' => null,
        'files_read' => null,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml('data-test="ask-no-tools-'.$answer->id.'"')
        ->assertDontSee('No tools');
});
