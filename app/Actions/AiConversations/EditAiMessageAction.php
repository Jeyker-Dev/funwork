<?php

namespace App\Actions\AiConversations;

use App\Actions\AiConversations\Support\ConversationReplyQueue;
use App\Enums\AiMessageRole;
use App\Exceptions\AiConversations\AiMessageTooLongException;
use App\Exceptions\AiConversations\AiReplyPendingException;
use App\Exceptions\AiConversations\CannotEditAiMessageException;
use App\Exceptions\AiConversations\EmptyAiMessageException;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EditAiMessageAction
{
    public function __construct(
        private readonly ConversationReplyQueue $replyQueue,
    ) {}

    public function __invoke(AiMessage $userMessage, User $user, string $content): AiMessage
    {
        $conversation = $userMessage->conversation;
        Gate::forUser($user)->authorize('send', $conversation);

        $trimmed = trim($content);

        if ($trimmed === '') {
            throw EmptyAiMessageException::make();
        }

        if (mb_strlen($trimmed) > SendAiMessageAction::MAX_CONTENT_LENGTH) {
            throw AiMessageTooLongException::max(SendAiMessageAction::MAX_CONTENT_LENGTH);
        }

        $assistantMessage = DB::transaction(function () use ($conversation, $userMessage, $user, $trimmed): AiMessage {
            $lockedConversation = AiConversation::query()
                ->with(['project', 'companionDevice'])
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            if ($lockedConversation->hasPendingReply()) {
                throw AiReplyPendingException::make();
            }

            $latestUserMessage = $lockedConversation->messages()
                ->where('role', AiMessageRole::User->value)
                ->reorder('id', 'desc')
                ->first();

            if (! $latestUserMessage instanceof AiMessage || $latestUserMessage->id !== $userMessage->id) {
                throw CannotEditAiMessageException::make();
            }

            $trailingAssistantIds = $lockedConversation->messages()
                ->where('role', AiMessageRole::Assistant->value)
                ->where('id', '>', $latestUserMessage->id)
                ->pluck('id')
                ->all();

            $latestUserMessage->update([
                'content' => $trimmed,
            ]);

            $this->replyQueue->cancelActiveAskJobs($trailingAssistantIds, 'Replaced by edited question.');

            if ($trailingAssistantIds !== []) {
                AiMessage::query()->whereIn('id', $trailingAssistantIds)->delete();
            }

            return $this->replyQueue->createPendingReply($lockedConversation, $user);
        });

        $this->replyQueue->dispatchJobIfApi($assistantMessage);

        return $assistantMessage;
    }
}
