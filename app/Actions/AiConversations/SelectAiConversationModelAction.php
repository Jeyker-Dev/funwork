<?php

namespace App\Actions\AiConversations;

use App\Exceptions\AiConversations\AiReplyPendingException;
use App\Exceptions\Companion\InvalidAgentModelException;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class SelectAiConversationModelAction
{
    public function __invoke(
        AiConversation $conversation,
        User $user,
        ?string $modelId,
    ): AiConversation {
        Gate::forUser($user)->authorize('update', $conversation);

        if ($conversation->hasPendingReply()) {
            throw AiReplyPendingException::make();
        }

        if ($modelId !== null) {
            $agentKind = $conversation->companionAgentKind();
            $device = $conversation->companionDevice;

            if (
                ! $agentKind->supportsAskModels()
                || ! $device instanceof CompanionDevice
                || ! $device->hasAgentModel($agentKind->toCompanionAgentCli(), $modelId)
            ) {
                throw InvalidAgentModelException::notAvailableOnDevice();
            }
        }

        $conversation->selectAgentModel($modelId);

        return $conversation->refresh();
    }
}
