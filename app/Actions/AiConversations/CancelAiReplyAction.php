<?php

namespace App\Actions\AiConversations;

use App\Actions\AiConversations\Support\ConversationReplyQueue;
use App\Enums\AgentPermissionStatus;
use App\Enums\AiMessageRole;
use App\Exceptions\AiConversations\CannotCancelAiReplyException;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CancelAiReplyAction
{
    public function __construct(
        private readonly ConversationReplyQueue $replyQueue,
    ) {}

    public function __invoke(AiMessage $assistantMessage, User $user): AiMessage
    {
        $conversation = $assistantMessage->conversation;
        Gate::forUser($user)->authorize('send', $conversation);

        return DB::transaction(function () use ($conversation, $assistantMessage): AiMessage {
            $lockedConversation = AiConversation::query()
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            $lockedMessage = AiMessage::query()
                ->whereKey($assistantMessage->id)
                ->where('ai_conversation_id', $lockedConversation->id)
                ->where('role', AiMessageRole::Assistant->value)
                ->lockForUpdate()
                ->first();

            if (! $lockedMessage instanceof AiMessage || ! $lockedMessage->status->isPending()) {
                throw CannotCancelAiReplyException::make();
            }

            $lockedMessage->markCancelled();

            AiMessagePermission::query()
                ->where('ai_message_id', $lockedMessage->id)
                ->where('status', AgentPermissionStatus::Pending)
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $this->replyQueue->cancelActiveAskJobs([$lockedMessage->id], 'Cancelled by user.');
            $lockedConversation->touch();

            return $lockedMessage->refresh();
        });
    }
}
