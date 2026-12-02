<?php

namespace App\Actions\AiConversations;

use App\Actions\Companion\CreateAskAgentJobAction;
use App\Exceptions\AiConversations\CannotRetryAiReplyException;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RetryAiReplyAction
{
    public function __construct(
        private readonly CreateAskAgentJobAction $createAskJob,
    ) {}

    public function __invoke(AiMessage $assistantMessage, User $user): AiMessage
    {
        $conversation = $assistantMessage->conversation;
        Gate::forUser($user)->authorize('send', $conversation);

        [$retriedMessage, $dispatchesApiJob] = DB::transaction(function () use ($conversation, $assistantMessage, $user): array {
            $lockedConversation = AiConversation::query()
                ->with(['project', 'companionDevice'])
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            $latestAssistant = $lockedConversation->latestAssistantMessage();

            if (
                ! $latestAssistant instanceof AiMessage
                || $latestAssistant->id !== $assistantMessage->id
                || ! $latestAssistant->status->isFailed()
            ) {
                throw CannotRetryAiReplyException::make();
            }

            if ($lockedConversation->usesCompanionDevice()) {
                $device = $lockedConversation->companionDevice;

                if (! $device instanceof CompanionDevice) {
                    throw CompanionDeviceOfflineException::make();
                }

                $resolvedModelId = $lockedConversation->resolveCompanionModelIdForSend($device);
                $latestAssistant->resetToPendingForDevice($device);

                if ($lockedConversation->isDirty('agent_model_id')) {
                    $lockedConversation->save();
                } else {
                    $lockedConversation->touch();
                }

                ($this->createAskJob)($user, $lockedConversation->project, $device, $latestAssistant, $resolvedModelId);

                return [$latestAssistant->refresh(), false];
            }

            $latestAssistant->resetToPending();
            $lockedConversation->touch();

            return [$latestAssistant->refresh(), true];
        });

        if ($dispatchesApiJob) {
            GenerateAiReplyJob::dispatch($retriedMessage);
        }

        return $retriedMessage;
    }
}
