<?php

namespace App\Actions\Companion;

use App\Enums\AgentKind;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\DeviceAlreadyHasActiveAskException;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\User;

class CreateAskAgentJobAction
{
    public function __construct(
        private readonly EnsureDeviceReadyForProjectAction $ensureDeviceReady,
    ) {}

    public function __invoke(
        User $user,
        Project $project,
        CompanionDevice $device,
        AiMessage $assistantMessage,
        ?string $modelId = null,
        ?string $agent = null,
        ?string $effortId = null,
    ): CompanionJob {
        $agentKind = $agent !== null ? AgentKind::from($agent) : AgentKind::Antigravity;

        ($this->ensureDeviceReady)($user, $device, $project, $agentKind);

        $lockedDevice = CompanionDevice::query()
            ->whereKey($device->id)
            ->lockForUpdate()
            ->firstOrFail();

        ($this->ensureDeviceReady)($user, $lockedDevice, $project, $agentKind);

        $hasActiveAsk = AiMessage::query()
            ->where('companion_device_id', $lockedDevice->id)
            ->where('status', AiMessageStatus::Pending->value)
            ->whereKeyNot($assistantMessage->id)
            ->exists();

        if ($hasActiveAsk) {
            throw DeviceAlreadyHasActiveAskException::make();
        }

        $payload = [
            'ai_message_id' => $assistantMessage->id,
        ];

        if ($modelId !== null) {
            $payload['model_id'] = $modelId;
        }

        if ($agent !== null) {
            $payload['agent'] = $agent;
        }

        if ($effortId !== null) {
            $payload['effort_id'] = $effortId;
        }

        return CompanionJob::query()->create([
            'companion_device_id' => $lockedDevice->id,
            'user_id' => $user->id,
            'type' => CompanionJobType::AskAgent,
            'payload' => $payload,
            'status' => CompanionJobStatus::Pending,
            'expires_at' => now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS),
        ]);
    }
}
