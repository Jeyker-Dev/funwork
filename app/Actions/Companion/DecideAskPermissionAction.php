<?php

namespace App\Actions\Companion;

use App\Actions\Companion\Support\ApplyCompanionPermissionDecision;
use App\Events\AskPermissionDecided;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DecideAskPermissionAction
{
    public function __construct(
        private readonly ApplyCompanionPermissionDecision $applyDecision,
    ) {}

    public function __invoke(User $user, AiMessagePermission $permission, string $optionId): AiMessagePermission
    {
        $permission->loadMissing('aiMessage.conversation.project');
        $message = $permission->aiMessage;
        $conversation = $message->conversation;

        Gate::forUser($user)->authorize('decidePermission', $conversation);

        $targetStatus = $permission->resolveDecisionStatus($optionId);

        /** @var AiMessagePermission */
        return ($this->applyDecision)(
            permission: $permission,
            user: $user,
            optionId: $optionId,
            targetStatus: $targetStatus,
            beforeUpdate: static function () use ($message): void {
                $lockedMessage = AiMessage::query()
                    ->whereKey($message->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedMessage instanceof AiMessage || ! $lockedMessage->status->isPending()) {
                    throw AskMessageAlreadyFinishedException::make();
                }
            },
            afterUpdate: static function () use ($message, $conversation, $permission, $targetStatus, $optionId): void {
                AiMessage::query()
                    ->whereKey($message->id)
                    ->update(['updated_at' => now()]);

                $conversationId = (int) $conversation->id;
                $messageId = (int) $message->id;
                $permissionId = (int) $permission->id;
                $status = $targetStatus->value;

                DB::afterCommit(static function () use ($conversationId, $messageId, $permissionId, $status, $optionId): void {
                    AskPermissionDecided::dispatch(
                        $conversationId,
                        $messageId,
                        $permissionId,
                        $status,
                        $optionId,
                    );
                });
            },
        );
    }
}
