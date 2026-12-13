<?php

namespace App\Actions\AiConversations\Support;

use App\Actions\Companion\CreateAskAgentJobAction;
use App\Actions\Companion\EnsureDeviceReadyForProjectAction;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Jobs\GenerateAiReplyJob;
use App\Jobs\GenerateRunBriefDraftJob;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\User;

/**
 * Shared reply creation, reset, and job dispatch helper for Send, Regenerate, and Edit actions.
 */
class ConversationReplyQueue
{
    public function __construct(
        private readonly EnsureDeviceReadyForProjectAction $ensureDeviceReady,
        private readonly CreateAskAgentJobAction $createAskJob,
    ) {}

    public function createPendingReply(AiConversation $lockedConversation, User $user): AiMessage
    {
        if ($lockedConversation->usesCompanionDevice()) {
            $device = $this->requireReadyDevice($lockedConversation, $user);
            $resolvedModelId = $lockedConversation->resolveCompanionModelIdForSend($device);
            $resolvedEffortId = $lockedConversation->resolveCompanionEffortIdForSend($device);
            $agent = $lockedConversation->companionAgentKind()->askJobAgentValue();
            $this->saveConversationTimestampAndModel($lockedConversation);

            $assistantMessage = $lockedConversation->messages()->create([
                'companion_device_id' => $device->id,
                'role' => AiMessageRole::Assistant,
                'content' => '',
                'device_label' => $device->name,
                'status' => AiMessageStatus::Pending,
            ]);

            ($this->createAskJob)($user, $lockedConversation->project, $device, $assistantMessage, $resolvedModelId, $agent, $resolvedEffortId);

            return $assistantMessage;
        }

        $this->saveConversationTimestampAndModel($lockedConversation);

        return $lockedConversation->messages()->create([
            'role' => AiMessageRole::Assistant,
            'content' => '',
            'status' => AiMessageStatus::Pending,
        ]);
    }

    public function resetExistingReply(AiConversation $lockedConversation, AiMessage $assistantMessage, User $user): AiMessage
    {
        $assistantMessage->permissions()->delete();
        $this->cancelActiveAskJobs([$assistantMessage->id], 'Replaced by regenerated reply.');

        if ($lockedConversation->usesCompanionDevice()) {
            $device = $this->requireReadyDevice($lockedConversation, $user);
            $resolvedModelId = $lockedConversation->resolveCompanionModelIdForSend($device);
            $resolvedEffortId = $lockedConversation->resolveCompanionEffortIdForSend($device);
            $agent = $lockedConversation->companionAgentKind()->askJobAgentValue();
            $assistantMessage->resetToPendingForDevice($device);
            $this->saveConversationTimestampAndModel($lockedConversation);

            ($this->createAskJob)($user, $lockedConversation->project, $device, $assistantMessage, $resolvedModelId, $agent, $resolvedEffortId);

            return $assistantMessage->refresh();
        }

        $assistantMessage->resetToPending();
        $this->saveConversationTimestampAndModel($lockedConversation);

        return $assistantMessage->refresh();
    }

    /**
     * @param  list<int>  $assistantMessageIds
     */
    public function cancelActiveAskJobs(array $assistantMessageIds, string $reason): void
    {
        if ($assistantMessageIds === []) {
            return;
        }

        CompanionJob::query()
            ->where('type', CompanionJobType::AskAgent)
            ->whereIn('status', [CompanionJobStatus::Pending, CompanionJobStatus::Claimed])
            ->where(static function ($query) use ($assistantMessageIds): void {
                foreach ($assistantMessageIds as $messageId) {
                    $query->orWhere('payload->ai_message_id', $messageId);
                }
            })
            ->update([
                'status' => CompanionJobStatus::Failed,
                'result' => json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
                'completed_at' => now(),
            ]);
    }

    public function dispatchJobIfApi(AiMessage $assistantMessage): void
    {
        if ($assistantMessage->companion_device_id === null) {
            GenerateAiReplyJob::dispatch($assistantMessage);
        }
    }

    public function dispatchRunBriefDraft(
        RunBrief $runBrief,
        AiConversation $conversation,
        Task $task,
        int $historyCap,
    ): void {
        GenerateRunBriefDraftJob::dispatch($runBrief, $conversation, $task, $historyCap);
    }

    private function requireReadyDevice(AiConversation $lockedConversation, User $user): CompanionDevice
    {
        $device = $lockedConversation->companionDevice;

        if (! $device instanceof CompanionDevice) {
            throw CompanionDeviceOfflineException::make();
        }

        ($this->ensureDeviceReady)($user, $device, $lockedConversation->project, $lockedConversation->companionAgentKind());

        return $device;
    }

    private function saveConversationTimestampAndModel(AiConversation $lockedConversation): void
    {
        $lockedConversation->updated_at = now();
        $lockedConversation->save();
    }
}
