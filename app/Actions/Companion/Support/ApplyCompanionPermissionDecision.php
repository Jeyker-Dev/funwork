<?php

namespace App\Actions\Companion\Support;

use App\Enums\AgentPermissionStatus;
use App\Exceptions\Companion\AgentPermissionAlreadyDecidedException;
use App\Exceptions\Companion\AgentPermissionExpiredException;
use App\Models\AgentRunPermission;
use App\Models\AiMessagePermission;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Performs the shared atomic conditional permission decision update and
 * expiration / conflict resolution for both AgentRunPermission and AiMessagePermission.
 */
class ApplyCompanionPermissionDecision
{
    /**
     * @template TPermission of AgentRunPermission|AiMessagePermission
     *
     * @param  TPermission  $permission
     * @param  Closure(): void|null  $beforeUpdate
     * @param  Closure(): void|null  $afterUpdate
     * @return TPermission
     */
    public function __invoke(
        AgentRunPermission|AiMessagePermission $permission,
        User $user,
        string $optionId,
        AgentPermissionStatus $targetStatus,
        ?Closure $beforeUpdate = null,
        ?Closure $afterUpdate = null,
    ): AgentRunPermission|AiMessagePermission {
        $updated = DB::transaction(function () use ($permission, $user, $optionId, $targetStatus, $beforeUpdate, $afterUpdate): int {
            if ($beforeUpdate !== null) {
                $beforeUpdate();
            }

            $now = now();

            $affected = $permission::query()
                ->whereKey($permission->getKey())
                ->where('status', AgentPermissionStatus::Pending)
                ->where('expires_at', '>', $now)
                ->update([
                    'status' => $targetStatus,
                    'chosen_option_id' => $optionId,
                    'decided_by' => $user->id,
                    'decided_at' => $now,
                ]);

            if ($affected !== 1) {
                return 0;
            }

            if ($afterUpdate !== null) {
                $afterUpdate();
            }

            return 1;
        });

        if ($updated === 1) {
            return $permission->refresh();
        }

        $fresh = $permission->fresh();

        if ($fresh !== null && $fresh->isPending() && $fresh->isExpired()) {
            $permission::query()
                ->whereKey($permission->getKey())
                ->where('status', AgentPermissionStatus::Pending)
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            throw AgentPermissionExpiredException::make();
        }

        if ($fresh !== null && $fresh->status === AgentPermissionStatus::Expired) {
            throw AgentPermissionExpiredException::make();
        }

        throw AgentPermissionAlreadyDecidedException::make();
    }
}
