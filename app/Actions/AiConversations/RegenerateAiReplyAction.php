<?php

namespace App\Actions\AiConversations;

use App\Actions\AiConversations\Support\ConversationReplyQueue;
use App\Exceptions\AiConversations\CannotRetryAiReplyException;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RegenerateAiReplyAction
{
    public function __construct(
        private readonly ConversationReplyQueue $replyQueue,
    ) {}

    public function __invoke(AiMessage $assistantMessage, User $user): AiMessage
    {
        $conversation = $assistantMessage->conversation;
        Gate::forUser($user)->authorize('send', $conversation);

        $regenerated = DB::transaction(function () use ($conversation, $assistantMessage, $user): AiMessage {
            $lockedConversation = AiConversation::query()
                ->with(['project', 'companionDevice'])
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            $latestAssistant = $lockedConversation->latestAssistantMessage();

            if (
                ! $latestAssistant instanceof AiMessage
                || $latestAssistant->id !== $assistantMessage->id
                || $latestAssistant->status->isPending()
            ) {
                throw CannotRetryAiReplyException::make();
            }

            return $this->replyQueue->resetExistingReply($lockedConversation, $latestAssistant, $user);
        });

        $this->replyQueue->dispatchJobIfApi($regenerated);

        return $regenerated;
    }
}
