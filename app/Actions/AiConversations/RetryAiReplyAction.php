<?php

namespace App\Actions\AiConversations;

use App\Exceptions\AiConversations\CannotRetryAiReplyException;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class RetryAiReplyAction
{
    public function __construct(
        private readonly RegenerateAiReplyAction $regenerateReply,
    ) {}

    public function __invoke(AiMessage $assistantMessage, User $user): AiMessage
    {
        $conversation = $assistantMessage->conversation;
        Gate::forUser($user)->authorize('send', $conversation);

        $fresh = $assistantMessage->fresh();

        if (! $fresh instanceof AiMessage || ! $fresh->status->isFailed()) {
            throw CannotRetryAiReplyException::make();
        }

        return ($this->regenerateReply)($fresh, $user);
    }
}
