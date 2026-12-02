<?php

use App\Actions\AiConversations\BuildAiChatMessagesAction;
use App\Actions\AiConversations\CancelAiReplyAction;
use App\Actions\AiConversations\EditAiMessageAction;
use App\Actions\AiConversations\RegenerateAiReplyAction;
use App\Actions\AiConversations\SelectAiConversationModelAction;
use App\Actions\AiConversations\SendAiMessageAction;
use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\AiConversations\SwitchAiConversationSourceAction;
use App\Actions\Companion\ShowCompanionAskAction;
use App\Contracts\AiProvider;
use App\Data\AiProviders\AiReply;
use App\Enums\AgentPermissionStatus;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobType;
use App\Exceptions\AiConversations\AiReplyPendingException;
use App\Exceptions\AiConversations\CannotCancelAiReplyException;
use App\Exceptions\AiConversations\CannotEditAiMessageException;
use App\Exceptions\AiConversations\CannotRetryAiReplyException;
use App\Exceptions\AiConversations\EmptyAiMessageException;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConnection;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\User;
use App\Services\AiProviders\AiProviderResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;

it('cancels a pending ask, keeps partial text, expires pending permissions, and allows asking again immediately', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device);
    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'First question');
    $pending->update(['content' => 'Partial streamed output']);

    $permission = AiMessagePermission::factory()->for($pending, 'aiMessage')->create();

    expect(fn () => app(CancelAiReplyAction::class)($pending, $otherUser))
        ->toThrow(AuthorizationException::class);

    $cancelled = app(CancelAiReplyAction::class)($pending, $owner);

    expect($cancelled->status)->toBe(AiMessageStatus::Cancelled)
        ->and($cancelled->content)->toBe('Partial streamed output')
        ->and($permission->fresh()->status)->toBe(AgentPermissionStatus::Expired);

    expect(fn () => app(CancelAiReplyAction::class)($cancelled, $owner))
        ->toThrow(CannotCancelAiReplyException::class);

    // Can immediately send a follow-up question.
    $nextPending = app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Immediate follow-up');
    expect($nextPending->status)->toBe(AiMessageStatus::Pending);
});

it('discards a late API reply when the pending message was cancelled while the request was in flight', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $connection);
    $pending = app(SendAiMessageAction::class)($conversation, $owner, 'Will I be cancelled?');
    $pending->update(['content' => '']);

    $fakeProvider = new class($pending, $owner) implements AiProvider
    {
        public function __construct(
            private readonly AiMessage $pending,
            private readonly User $owner,
        ) {}

        public function chat(AiConnection $connection, array $messages): AiReply
        {
            // Simulate user clicking Stop while the HTTP request is in flight.
            app(CancelAiReplyAction::class)($this->pending->fresh(), $this->owner);

            return new AiReply(text: 'Late API response that should be discarded', model: 'gpt-5');
        }
    };

    app()->instance(AiProvider::class, $fakeProvider);

    (new GenerateAiReplyJob($pending))->handle(
        app(AiProviderResolver::class),
        app(BuildAiChatMessagesAction::class),
    );

    $fresh = $pending->fresh();
    expect($fresh->status)->toBe(AiMessageStatus::Cancelled)
        ->and($fresh->content)->toBe('')
        ->and($fresh->model)->toBeNull();
});

it('regenerates only the latest assistant message (completed, failed, or cancelled) using the current source and model', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $connection = AiConnection::factory()->default()->create(['user_id' => $owner->id]);
    $device = CompanionDevice::factory()->for($owner)->create([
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

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device);
    $firstReply = app(SendAiMessageAction::class)($conversation, $owner, 'First question');
    $firstReply->markCompleted('First answer', 'gemini-4-neon-high');

    $secondReply = app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Second question');
    $secondReply->update([
        'content' => 'Old second answer',
        'files_read' => ['app/Models/Task.php'],
        'tools_used' => ['skills' => ['clean-code']],
        'status' => AiMessageStatus::Completed,
        'model' => 'gemini-4-neon-high',
    ]);
    $oldPermission = AiMessagePermission::factory()->for($secondReply, 'aiMessage')->create();

    // Non-owner cannot regenerate.
    expect(fn () => app(RegenerateAiReplyAction::class)($secondReply, $otherUser))
        ->toThrow(AuthorizationException::class);

    // Earlier assistant message cannot be regenerated.
    expect(fn () => app(RegenerateAiReplyAction::class)($firstReply, $owner))
        ->toThrow(CannotRetryAiReplyException::class);

    // Switch model on device, then regenerate latest completed answer.
    app(SelectAiConversationModelAction::class)($conversation->fresh(), $owner, 'gemini-4-neon-low');
    $regenerated = app(RegenerateAiReplyAction::class)($secondReply->fresh(), $owner);

    $latestJob = CompanionJob::query()->where('type', CompanionJobType::AskAgent)->latest('id')->firstOrFail();

    expect($regenerated->id)->toBe($secondReply->id)
        ->and($regenerated->status)->toBe(AiMessageStatus::Pending)
        ->and($regenerated->content)->toBe('')
        ->and($regenerated->files_read)->toBeNull()
        ->and($regenerated->tools_used)->toBeNull()
        ->and(AiMessagePermission::query()->find($oldPermission->id))->toBeNull()
        ->and($latestJob->payload['model_id'] ?? null)->toBe('gemini-4-neon-low');

    // Pending reply cannot be regenerated.
    expect(fn () => app(RegenerateAiReplyAction::class)($regenerated, $owner))
        ->toThrow(CannotRetryAiReplyException::class);

    // Cancel and regenerate after switching to API connection.
    app(CancelAiReplyAction::class)($regenerated, $owner);
    app(SwitchAiConversationSourceAction::class)($conversation->fresh(), $owner, $connection);

    $apiRegenerated = app(RegenerateAiReplyAction::class)($regenerated->fresh(), $owner);
    expect($apiRegenerated->status)->toBe(AiMessageStatus::Pending)
        ->and($apiRegenerated->companion_device_id)->toBeNull();

    Queue::assertPushed(
        GenerateAiReplyJob::class,
        fn (GenerateAiReplyJob $job): bool => $job->assistantMessage->is($apiRegenerated),
    );
});

it('edits only the latest user question, discards its answer, and preserves fresh-session previous_assistant_message_id semantics', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $conversation = app(StartAiConversationAction::class)($owner, $project, $device);
    $answer1 = app(SendAiMessageAction::class)($conversation, $owner, 'Question 1');
    $answer1->markCompleted('Answer 1', 'gemini-4-neon-high');

    $answer2 = app(SendAiMessageAction::class)($conversation->fresh(), $owner, 'Question 2');
    $answer2->markCompleted('Answer 2', 'gemini-4-neon-high');

    $userMessages = $conversation->messages()->where('role', AiMessageRole::User->value)->get();
    $question1 = $userMessages[0];
    $question2 = $userMessages[1];

    // Non-owner rejected.
    expect(fn () => app(EditAiMessageAction::class)($question2, $otherUser, 'Updated'))
        ->toThrow(AuthorizationException::class);

    // Older question rejected.
    expect(fn () => app(EditAiMessageAction::class)($question1, $owner, 'Updated Q1'))
        ->toThrow(CannotEditAiMessageException::class);

    // Empty content rejected.
    expect(fn () => app(EditAiMessageAction::class)($question2, $owner, '   '))
        ->toThrow(EmptyAiMessageException::class);

    // Edit latest question: updates text, discards Answer 2, creates Answer 3 pending.
    $answer3 = app(EditAiMessageAction::class)($question2, $owner, 'Edited Question 2');

    expect($question2->fresh()->content)->toBe('Edited Question 2')
        ->and(AiMessage::query()->find($answer2->id))->toBeNull()
        ->and($answer3->status)->toBe(AiMessageStatus::Pending)
        ->and($answer3->id)->not->toBe($answer2->id);

    // Warm-session check: previous_assistant_message_id is Answer 1 (NOT Answer 2), so companion sees mismatch with lastCompleted (Answer 2) and starts fresh.
    $askPayload = app(ShowCompanionAskAction::class)($device, $answer3->id);
    expect($askPayload['question'])->toBe('Edited Question 2')
        ->and($askPayload['previous_assistant_message_id'])->toBe($answer1->id);

    // Cannot edit while pending.
    expect(fn () => app(EditAiMessageAction::class)($question2->fresh(), $owner, 'Again'))
        ->toThrow(AiReplyPendingException::class);

    // If first question is edited (after deleting/when only 1 turn exists), previous_assistant_message_id is null.
    $answer3->markCompleted('Done', 'gemini-4-neon-high');

    $convSingle = app(StartAiConversationAction::class)($owner, $project, $device);
    $singleAnswer = app(SendAiMessageAction::class)($convSingle, $owner, 'Only question');
    $singleAnswer->markCompleted('Only answer', 'gemini-4-neon-high');
    $singleUserMsg = $convSingle->messages()->where('role', AiMessageRole::User->value)->firstOrFail();

    $newSingleAnswer = app(EditAiMessageAction::class)($singleUserMsg, $owner, 'Edited only question');
    $singlePayload = app(ShowCompanionAskAction::class)($device, $newSingleAnswer->id);

    expect($singlePayload['previous_assistant_message_id'])->toBeNull();
});
