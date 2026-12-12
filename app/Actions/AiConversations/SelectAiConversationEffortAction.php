<?php

namespace App\Actions\AiConversations;

use App\Exceptions\AiConversations\AiReplyPendingException;
use App\Exceptions\Companion\InvalidAgentEffortException;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class SelectAiConversationEffortAction
{
    public function __invoke(
        AiConversation $conversation,
        User $user,
        ?string $effortId,
    ): AiConversation {
        Gate::forUser($user)->authorize('update', $conversation);

        if ($conversation->hasPendingReply()) {
            throw AiReplyPendingException::make();
        }

        if ($effortId !== null) {
            $agentKind = $conversation->companionAgentKind();
            $device = $conversation->companionDevice;

            if (
                ! $agentKind->supportsAskEfforts()
                || ! $device instanceof CompanionDevice
                || ! $device->hasAgentEffort($agentKind->toCompanionAgentCli(), $effortId)
            ) {
                throw InvalidAgentEffortException::notAvailableOnDevice();
            }
        }

        $conversation->selectAgentEffort($effortId);

        return $conversation->refresh();
    }
}
