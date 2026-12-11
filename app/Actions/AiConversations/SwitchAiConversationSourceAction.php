<?php

namespace App\Actions\AiConversations;

use App\Actions\Companion\EnsureDeviceReadyForProjectAction;
use App\Enums\AgentKind;
use App\Exceptions\AiConversations\AiReplyPendingException;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class SwitchAiConversationSourceAction
{
    public function __construct(
        private readonly EnsureDeviceReadyForProjectAction $ensureDeviceReady,
    ) {}

    public function __invoke(
        AiConversation $conversation,
        User $user,
        AiConnection|CompanionDevice $source,
        AgentKind $agent = AgentKind::Antigravity,
    ): AiConversation {
        Gate::forUser($user)->authorize('update', $conversation);

        if ($conversation->hasPendingReply()) {
            throw AiReplyPendingException::make();
        }

        if ($source instanceof CompanionDevice) {
            $conversation->loadMissing('project');
            ($this->ensureDeviceReady)($user, $source, $conversation->project, $agent);
            $conversation->selectCompanionDevice($source, $agent);

            return $conversation->refresh();
        }

        Gate::forUser($user)->authorize('view', $source);
        $conversation->selectAiConnection($source);

        return $conversation->refresh();
    }
}
