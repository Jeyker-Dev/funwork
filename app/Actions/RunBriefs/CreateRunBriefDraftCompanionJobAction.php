<?php

namespace App\Actions\RunBriefs;

use App\Actions\Companion\EnsureDeviceReadyForProjectAction;
use App\Data\AiProviders\AiChatMessage;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Models\AiConversation;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\RunBrief;

class CreateRunBriefDraftCompanionJobAction
{
    public function __construct(
        private readonly EnsureDeviceReadyForProjectAction $ensureDeviceReady,
    ) {}

    /**
     * @param  list<AiChatMessage>  $messages
     */
    public function __invoke(RunBrief $runBrief, AiConversation $conversation, array $messages): CompanionJob
    {
        $device = $conversation->companionDevice;

        if (! $device instanceof CompanionDevice) {
            throw CompanionDeviceOfflineException::make();
        }

        $agentKind = $conversation->companionAgentKind();
        ($this->ensureDeviceReady)($conversation->user, $device, $conversation->project, $agentKind);

        $payload = ['run_brief_id' => $runBrief->id];

        $agent = $agentKind->askJobAgentValue();

        if ($agent !== null) {
            $payload['agent'] = $agent;
        }

        $modelId = $conversation->resolveCompanionModelIdForSend($device);

        if ($modelId !== null) {
            $payload['model_id'] = $modelId;
        }

        $effortId = $conversation->resolveCompanionEffortIdForSend($device);

        if ($effortId !== null) {
            $payload['effort_id'] = $effortId;
        }

        $payload['messages'] = array_map(
            static fn (AiChatMessage $message): array => [
                'role' => $message->role->value,
                'content' => $message->content,
            ],
            $messages,
        );

        return CompanionJob::query()->create([
            'companion_device_id' => $device->id,
            'user_id' => $conversation->user_id,
            'type' => CompanionJobType::RunBriefDraft,
            'payload' => $payload,
            'status' => CompanionJobStatus::Pending,
            'expires_at' => now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS),
        ]);
    }
}
