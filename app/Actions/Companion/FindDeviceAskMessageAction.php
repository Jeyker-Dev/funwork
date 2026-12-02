<?php

namespace App\Actions\Companion;

use App\Enums\AiMessageRole;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\AskMessageNotFoundException;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;

class FindDeviceAskMessageAction
{
    public function find(CompanionDevice $device, int $messageId): AiMessage
    {
        $message = AiMessage::query()
            ->with(['conversation.project', 'conversation.user'])
            ->whereKey($messageId)
            ->where('role', AiMessageRole::Assistant->value)
            ->first();

        return $this->verifyOwnership($device, $message);
    }

    public function findForUpdate(CompanionDevice $device, int $messageId): AiMessage
    {
        $message = AiMessage::query()
            ->with(['conversation.project', 'conversation.user'])
            ->whereKey($messageId)
            ->where('role', AiMessageRole::Assistant->value)
            ->lockForUpdate()
            ->first();

        return $this->verifyOwnership($device, $message);
    }

    private function verifyOwnership(CompanionDevice $device, ?AiMessage $message): AiMessage
    {
        if (! $message instanceof AiMessage) {
            throw AskMessageNotFoundException::make();
        }

        if (! $message->conversation instanceof AiConversation || $message->conversation->user_id !== $device->user_id) {
            throw AskMessageNotFoundException::make();
        }

        if ($message->companion_device_id !== null && $message->companion_device_id !== $device->id) {
            throw AskMessageNotFoundException::make();
        }

        $hasJob = CompanionJob::query()
            ->where('companion_device_id', $device->id)
            ->where('user_id', $device->user_id)
            ->where('type', CompanionJobType::AskAgent)
            ->where('payload->ai_message_id', $message->id)
            ->exists();

        if (! $hasJob) {
            throw AskMessageNotFoundException::make();
        }

        return $message;
    }
}
