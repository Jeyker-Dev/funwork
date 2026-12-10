<?php

use App\Actions\AiConversations\SendAiMessageAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\AiProvider;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

test('ask page renders for project owner, shows Ask in sidebar, and denies non-owners or foreign conversations', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $otherProject = Project::factory()->create(['owner_id' => $owner->id]);

    $ownerConversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'title' => 'Allowed Chat',
    ]);
    $otherProjectConversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $otherProject->id,
        'title' => 'Other Project Chat',
    ]);
    $intruderConversation = AiConversation::factory()->create([
        'user_id' => $intruder->id,
        'project_id' => $project->id,
        'title' => 'Intruder Chat',
    ]);

    $this->actingAs($owner)
        ->get(route('project.ask', $project))
        ->assertSuccessful()
        ->assertSeeLivewire('pages::projects.ask')
        ->assertSee('Ask')
        ->assertSee(route('project.ask', $project));

    $this->actingAs($owner)
        ->get(route('project.ask', [$project, $ownerConversation]))
        ->assertSuccessful()
        ->assertSee('Allowed Chat');

    $this->actingAs($intruder)
        ->get(route('project.ask', $project))
        ->assertForbidden();

    $this->actingAs($owner)
        ->get(route('project.ask', [$project, $intruderConversation]))
        ->assertForbidden();

    $this->actingAs($owner)
        ->get(route('project.ask', [$project, $otherProjectConversation]))
        ->assertNotFound();
});

test('history lists only the users conversations for this project most recent first, and supports new, rename, and delete', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $otherProject = Project::factory()->create(['owner_id' => $owner->id]);

    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $older = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'title' => 'Older Thread',
        'updated_at' => now()->subHours(2),
    ]);
    $newer = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'title' => 'Newer Thread',
        'updated_at' => now()->subMinutes(5),
    ]);
    AiConversation::factory()->create([
        'user_id' => $otherUser->id,
        'project_id' => $project->id,
        'title' => 'Another Users Thread',
    ]);
    AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $otherProject->id,
        'title' => 'Another Projects Thread',
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSeeInOrder(['Newer Thread', 'Older Thread'])
        ->assertDontSee('Another Users Thread')
        ->assertDontSee('Another Projects Thread');

    // Inline rename.
    $component->call('startRename', $older->id)
        ->set('renameTitle', 'Renamed Thread')
        ->call('saveRename')
        ->assertHasNoErrors()
        ->assertSee('Renamed Thread');

    expect($older->fresh()->title)->toBe('Renamed Thread');

    // New chat clears active selection.
    $component->call('selectConversation', $newer->id)
        ->assertSet('conversationId', $newer->id)
        ->call('newChat')
        ->assertSet('conversationId', null);

    // Delete with confirmation.
    $component->call('confirmDelete', $older->id)
        ->call('deleteConversation')
        ->assertHasNoErrors()
        ->assertDontSee('Renamed Thread');

    expect(AiConversation::find($older->id))->toBeNull();
});

test('sending a message creates a conversation, dispatches GenerateAiReplyJob, polls only while pending, and supports example questions', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertDontSeeHtml('wire:poll');

    $component->call('askExample', 'What tasks are open or blocked right now?')
        ->assertHasNoErrors();

    $conversation = AiConversation::query()->where('user_id', $owner->id)->firstOrFail();
    $pending = $conversation->messages()->where('status', AiMessageStatus::Pending->value)->firstOrFail();

    expect($conversation->title)->toBe('What tasks are open or blocked right now?');

    Queue::assertPushed(
        GenerateAiReplyJob::class,
        fn (GenerateAiReplyJob $job): bool => $job->assistantMessage->is($pending),
    );

    $component->assertSet('conversationId', $conversation->id)
        ->assertSet('draft', '')
        ->assertSeeHtml('wire:poll')
        ->assertSee('Thinking');

    // Completing the reply stops polling.
    $pending->markCompleted('See **ADR-001** and #14.', 'gpt-5');

    $component->call('$refresh')
        ->assertDontSeeHtml('wire:poll')
        ->assertSee('gpt-5')
        ->assertSeeHtml('data-source-chip');
});

test('completed replies sanitize HTML and failed replies display stored error with Retry only on latest failed reply', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'title' => 'Security check',
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Check this',
    ]);
    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
        'content' => "<script>alert(\"xss\")</script>\n\nSee ADR-002 and \"Security Notes\".",
        'model' => 'claude-sonnet-5-5',
    ]);
    $failed = AiMessage::factory()->failed('Your OpenAI key was rejected. Update it in Settings → Integrations.')->create([
        'ai_conversation_id' => $conversation->id,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml('<script>alert("xss")</script>')
        ->assertSeeHtml('data-source-chip')
        ->assertSee('claude-sonnet-5-5')
        ->assertSee('Your OpenAI key was rejected. Update it in Settings → Integrations.')
        ->assertSee('Retry');

    $component->call('retryReply', $failed->id)
        ->assertHasNoErrors()
        ->assertSeeHtml('wire:poll');

    expect($failed->fresh()->status)->toBe(AiMessageStatus::Pending);

    Queue::assertPushed(
        GenerateAiReplyJob::class,
        fn (GenerateAiReplyJob $job): bool => $job->assistantMessage->is($failed),
    );
});

test('missing connection shows Settings link instead of composer, and rate limit / too-long errors appear under composer', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSee('Settings → Integrations')
        ->assertSee(route('integrations.edit'))
        ->assertDontSeeHtml('data-test="ask-composer"');

    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertSeeHtml('data-test="ask-composer"');

    // Too-long validation error under composer.
    $component->set('draft', str_repeat('a', SendAiMessageAction::MAX_CONTENT_LENGTH + 1))
        ->call('sendMessage')
        ->assertHasErrors(['draft']);

    // Rate limit error under composer.
    $limiter = RateLimiter::limiter(SendAiMessageAction::RATE_LIMITER_NAME);
    $limit = $limiter($owner);
    RateLimiter::clear($limit->key);

    for ($i = 0; $i < SendAiMessageAction::MAX_MESSAGES_PER_HOUR; $i++) {
        RateLimiter::hit($limit->key, $limit->decaySeconds);
    }

    $component->set('draft', 'Message 31')
        ->call('sendMessage')
        ->assertHasErrors(['draft']);
});

test('never exposes API keys or base URLs in rendered HTML or Livewire snapshots', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $secretKey = 'sk-custom-super-secret-do-not-leak-8888';
    $secretBaseUrl = 'https://private-llm.internal.example/v1';

    $connection = AiConnection::factory()->custom($secretBaseUrl)->default()->create([
        'user_id' => $owner->id,
        'provider' => AiProvider::Custom,
        'api_key' => $secretKey,
    ]);

    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'ai_connection_id' => $connection->id,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml($secretKey)
        ->assertDontSeeHtml($secretBaseUrl);

    $snapshotJson = json_encode($component->snapshot);

    expect($snapshotJson)
        ->not->toContain($secretKey)
        ->not->toContain($secretBaseUrl)
        ->not->toContain('aiConnection')
        ->not->toContain('api_key');
});

test('another user receives 403 on conversation actions inside the Ask page component', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
    ]);
    $failed = AiMessage::factory()->failed()->create([
        'ai_conversation_id' => $conversation->id,
    ]);

    Livewire::actingAs($intruder)
        ->test('pages::projects.ask', ['project' => $project])
        ->assertForbidden();

    // Even if ownership changed mid-session, actions on foreign conversations are forbidden.
    $actions = [
        fn ($c) => $c->call('selectConversation', $conversation->id),
        fn ($c) => $c->call('startRename', $conversation->id),
        fn ($c) => $c->call('confirmDelete', $conversation->id),
        fn ($c) => $c->call('retryReply', $failed->id),
    ];

    foreach ($actions as $invoke) {
        $project->update(['owner_id' => $owner->id]);
        $component = Livewire::actingAs($owner)
            ->test('pages::projects.ask', ['project' => $project]);

        $project->update(['owner_id' => $intruder->id]);

        $invoke($component)->assertForbidden();
    }
});

test('pending reply renders streaming attributes and toggles wire:poll based on echoConnected', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'ai_connection_id' => $connection->id,
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'Explain the streaming setup.',
    ]);

    $pending = AiMessage::factory()->pending()->create([
        'ai_conversation_id' => $conversation->id,
        'content' => 'Starting answer...',
        'last_chunk_sequence' => 3,
    ]);

    $expectedSequences = htmlspecialchars(json_encode([(string) $pending->id => 3]), ENT_QUOTES, 'UTF-8');

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSet('echoConnected', false)
        ->assertSeeHtml('wire:poll.2s')
        ->assertSeeHtml('data-conversation-id="'.$conversation->id.'"')
        ->assertSeeHtml('data-pending-message-ids="'.$pending->id.'"')
        ->assertSeeHtml('data-pending-sequences="'.$expectedSequences.'"')
        ->assertSeeHtml('data-test="ask-streamed-text-'.$pending->id.'"')
        ->assertSee('Starting answer...')
        ->assertSee('Thinking')
        ->assertSeeHtml('x-show="isPendingMessage('.$pending->id.')"');

    $component->set('echoConnected', true)
        ->assertSet('echoConnected', true)
        ->assertSeeHtml('wire:poll.10s')
        ->assertDontSeeHtml('wire:poll.2s')
        ->assertSeeHtml('data-pending-message-ids="'.$pending->id.'"')
        ->assertSee('Thinking');

    $component->set('echoConnected', false)
        ->assertSet('echoConnected', false)
        ->assertSeeHtml('wire:poll.2s');

    $pending->markCompleted('Complete answer.', 'gpt-5');

    $component->call('$refresh')
        ->assertSet('hasPendingReply', false)
        ->assertDontSeeHtml('wire:poll')
        ->assertSeeHtml('data-pending-message-ids=""')
        ->assertSeeHtml('data-pending-sequences="{}"')
        ->assertSee('Complete answer.');
});

test('tracks every pending assistant message id in data-pending-message-ids when multiple are pending', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $conversation = AiConversation::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'ai_connection_id' => $connection->id,
    ]);

    AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::User,
        'status' => AiMessageStatus::Completed,
        'content' => 'First question',
    ]);

    $firstPending = AiMessage::factory()->pending()->create([
        'ai_conversation_id' => $conversation->id,
        'content' => '',
        'last_chunk_sequence' => 2,
    ]);

    $secondPending = AiMessage::factory()->pending()->create([
        'ai_conversation_id' => $conversation->id,
        'content' => '',
        'last_chunk_sequence' => 5,
    ]);

    $expectedSequences = htmlspecialchars(json_encode([
        (string) $firstPending->id => 2,
        (string) $secondPending->id => 5,
    ]), ENT_QUOTES, 'UTF-8');

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-pending-message-ids="'.$firstPending->id.','.$secondPending->id.'"')
        ->assertSeeHtml('data-pending-sequences="'.$expectedSequences.'"')
        ->assertSeeHtml('data-test="ask-streamed-text-'.$firstPending->id.'"')
        ->assertSeeHtml('data-test="ask-streamed-text-'.$secondPending->id.'"');
});
