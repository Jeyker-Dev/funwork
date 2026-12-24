<?php

use App\Enums\AgentKind;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\RunBriefStatus;
use App\Jobs\GenerateRunBriefDraftJob;
use App\Models\AgentRun;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('ask shows the brief draft card for a conversation with a linked task and hides it when there is no linked task', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id, 'title' => 'Ship Execution Briefs']);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $unlinked = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'task_id' => null,
    ]);
    $linked = AiConversation::factory()->forTask($task)->create([
        'user_id' => $owner->id,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $unlinked])
        ->assertDontSeeHtml('data-test="run-brief-card"');

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $linked])
        ->assertSeeHtml('data-test="run-brief-card"')
        ->assertSee('Generate brief');
});

test('user can request, wait through loading state, edit, and confirm a run brief in ask', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id, 'title' => 'Ship Execution Briefs']);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $owner->id,
    ]);
    $citedMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => 'We decided to use a JSON snapshot.',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->call('requestRunBriefDraft')
        ->assertHasNoErrors()
        ->assertSee('Generating brief…')
        ->assertSeeHtml('wire:poll');

    $draft = $conversation->runBriefs()->firstOrFail();

    Queue::assertPushed(
        GenerateRunBriefDraftJob::class,
        fn (GenerateRunBriefDraftJob $job): bool => $job->runBrief->is($draft),
    );

    // Simulate job completing the draft with citations.
    $draft->update([
        'content' => 'Generated brief content.',
        'sources' => [$citedMessage->id],
    ]);

    $component->call('$refresh')
        ->assertDontSee('Generating brief…')
        ->assertSee('Generated brief content.')
        ->assertSee('Message #'.$citedMessage->id)
        ->assertSeeHtml('#ai-message-'.$citedMessage->id)
        ->set('runBriefDraftContent', 'Edited brief content before confirmation.')
        ->call('confirmRunBrief')
        ->assertHasNoErrors()
        ->assertSee('Confirmed');

    expect($draft->fresh()->status)->toBe(RunBriefStatus::Confirmed)
        ->and($draft->fresh()->content)->toBe('Edited brief content before confirmation.')
        ->and($draft->fresh()->confirmed_at)->not->toBeNull();

    // Editing after confirmation creates a new draft version without altering the confirmed brief.
    $component->call('reviseRunBrief')
        ->assertHasNoErrors()
        ->assertSee('Confirm brief');

    $latestDraft = $conversation->runBriefs()->reorder('id', 'desc')->firstOrFail();

    expect($latestDraft->id)->not->toBe($draft->id)
        ->and($latestDraft->status)->toBe(RunBriefStatus::Draft)
        ->and($latestDraft->content)->toBe('Edited brief content before confirmation.')
        ->and($draft->fresh()->status)->toBe(RunBriefStatus::Confirmed);
});

test('failed draft generation shows an error state and does not render as a ready draft', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $owner->id,
    ]);

    RunBrief::factory()->failed('Provider timed out.')->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSee('Provider timed out.')
        ->assertDontSee('Confirm brief');
});

test('confirmed brief in ask shows Start run and renders picker with brief preview, while draft brief does not', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->planNotConfirmed()->create([
        'project_id' => $project->id,
        'title' => 'Ship Execution Briefs',
        'description' => 'Raw task description that should not replace the brief preview.',
    ]);
    TaskStep::factory()->for($task)->create(['title' => 'Write Pest specs', 'position' => 0]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $device = CompanionDevice::factory()->for($owner)->create([
        'name' => 'ask-laptop',
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    $conversation = AiConversation::factory()->forTask($task)->create([
        'user_id' => $owner->id,
    ]);
    $citedMessage = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
    ]);

    $draft = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Draft brief instructions.',
        'sources' => [$citedMessage->id],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml('data-test="ask-start-run-button"')
        ->assertDontSeeLivewire('projects.tasks.run-with-agent-modal');

    $draft->update([
        'status' => RunBriefStatus::Confirmed,
        'confirmed_at' => now(),
        'content' => 'Confirmed brief instructions for agent.',
    ]);

    $task->confirmPlan();

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation->fresh()])
        ->assertSeeHtml('data-test="ask-start-run-button"')
        ->assertSee('Start run')
        ->assertSeeLivewire('projects.tasks.run-with-agent-modal');

    $modal = Livewire::actingAs($owner)
        ->test('projects.tasks.run-with-agent-modal', [
            'project' => $project,
            'task' => $task,
            'runBriefId' => $draft->id,
            'conversationId' => $conversation->id,
        ])
        ->assertSee('Confirmed brief instructions for agent.')
        ->assertDontSee('Raw task description that should not replace the brief preview.');

    $modal->set('deviceId', $device->id)
        ->call('startRun')
        ->assertHasNoErrors();

    $run = AgentRun::query()->where('task_id', $task->id)->firstOrFail();

    expect($run->brief)->toMatchArray([
        'run_brief_id' => $draft->id,
        'ai_conversation_id' => $conversation->id,
        'content' => 'Confirmed brief instructions for agent.',
        'sources' => [$citedMessage->id],
    ])
        ->and($run->formattedPrompt())->toStartWith('Confirmed brief instructions for agent.')
        ->and($run->formattedPrompt())->toContain('Write Pest specs')
        ->and($run->formattedPrompt())->toContain('```keystone-plan')
        ->and($run->formattedPrompt())->not->toContain('Raw task description')
        ->and($run->agent)->toBe(AgentKind::Antigravity);
});

test('picker rejects starting a run with a draft brief or a brief from another conversation', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $device = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    $conversationA = AiConversation::factory()->forTask($task)->create(['user_id' => $owner->id]);
    $conversationB = AiConversation::factory()->forTask($task)->create(['user_id' => $owner->id]);

    $draftBrief = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversationA->id,
        'task_id' => $task->id,
        'content' => 'Unconfirmed draft brief.',
    ]);

    $otherConversationConfirmed = RunBrief::factory()->confirmed()->create([
        'ai_conversation_id' => $conversationB->id,
        'task_id' => $task->id,
        'content' => 'Brief from conversation B.',
    ]);

    Livewire::actingAs($owner)
        ->test('projects.tasks.run-with-agent-modal', [
            'project' => $project,
            'task' => $task,
            'runBriefId' => $draftBrief->id,
            'conversationId' => $conversationA->id,
        ])
        ->set('deviceId', $device->id)
        ->call('startRun')
        ->assertHasErrors(['runBrief']);

    Livewire::actingAs($owner)
        ->test('projects.tasks.run-with-agent-modal', [
            'project' => $project,
            'task' => $task,
            'runBriefId' => $otherConversationConfirmed->id,
            'conversationId' => $conversationA->id,
        ])
        ->set('deviceId', $device->id)
        ->call('startRun')
        ->assertHasErrors(['runBrief']);

    expect(AgentRun::query()->count())->toBe(0);
});
