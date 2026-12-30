<?php

namespace App\Actions\Companion;

use App\Data\Companion\ReportAgentRunPermissionData;
use App\Enums\AgentPermissionStatus;
use App\Events\AskPermissionCreated;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Exceptions\Companion\DuplicateAgentPermissionRequestException;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Support\BlockedPathMatcher;
use Illuminate\Support\Facades\DB;

class ReportAskPermissionAction
{
    public function __construct(
        private readonly FindDeviceAskMessageAction $findDeviceAskMessage,
    ) {}

    public function __invoke(CompanionDevice $device, int $messageId, ReportAgentRunPermissionData $input): AiMessagePermission
    {
        return DB::transaction(function () use ($device, $messageId, $input): AiMessagePermission {
            $message = $this->findDeviceAskMessage->findForUpdate($device, $messageId);

            if (! $message->status->isPending()) {
                throw AskMessageAlreadyFinishedException::make();
            }

            $alreadyExists = AiMessagePermission::query()
                ->where('ai_message_id', $message->id)
                ->where('acp_request_id', $input->acpRequestId)
                ->exists();

            if ($alreadyExists) {
                throw DuplicateAgentPermissionRequestException::make();
            }

            $now = now();

            $permission = AiMessagePermission::query()->create([
                'ai_message_id' => $message->id,
                'acp_request_id' => $input->acpRequestId,
                'title' => $input->title,
                'kind' => $input->kind,
                'folder' => $input->folder,
                'blocked_path' => BlockedPathMatcher::firstMatch(
                    $input->command ?? $input->title,
                    $message->conversation->project->effectiveBlockedPaths(),
                ),
                'options' => $input->options,
                'status' => AgentPermissionStatus::Pending,
                'expires_at' => $now->copy()->addSeconds(AiMessagePermission::DECISION_TIMEOUT_SECONDS),
            ]);

            $message->touch();

            $conversationId = (int) $message->ai_conversation_id;
            $createdMessageId = (int) $message->id;
            $permissionId = (int) $permission->id;
            $status = $permission->status->value;

            DB::afterCommit(static function () use ($conversationId, $createdMessageId, $permissionId, $status): void {
                AskPermissionCreated::dispatch(
                    $conversationId,
                    $createdMessageId,
                    $permissionId,
                    $status,
                );
            });

            return $permission;
        });
    }
}
