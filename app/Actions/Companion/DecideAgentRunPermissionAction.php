<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentPermissionAlreadyDecidedException;
use App\Exceptions\Companion\AgentPermissionExpiredException;
use App\Exceptions\Companion\InvalidAgentPermissionOptionException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DecideAgentRunPermissionAction
{
    public function __invoke(User $user, AgentRunPermission $permission, string $optionId): AgentRunPermission
    {
        $permission->loadMissing('agentRun');
        $run = $permission->agentRun;

        Gate::forUser($user)->authorize('decidePermission', $run);

        $matchedOption = collect($permission->options)
            ->first(static fn (mixed $option): bool => is_array($option) && ($option['optionId'] ?? null) === $optionId);

        if (! is_array($matchedOption)) {
            throw InvalidAgentPermissionOptionException::make();
        }

        $targetStatus = $this->resolveStatus($matchedOption, $optionId);

        $updated = DB::transaction(function () use ($user, $permission, $run, $optionId, $targetStatus): int {
            $now = now();

            $affected = AgentRunPermission::query()
                ->whereKey($permission->id)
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

            if ($run->status === AgentRunStatus::AwaitingApproval) {
                $hasRemainingPending = AgentRunPermission::query()
                    ->where('agent_run_id', $run->id)
                    ->where('status', AgentPermissionStatus::Pending)
                    ->exists();

                if (! $hasRemainingPending) {
                    AgentRun::query()
                        ->whereKey($run->id)
                        ->where('status', AgentRunStatus::AwaitingApproval)
                        ->update([
                            'status' => AgentRunStatus::Running,
                        ]);
                }
            }

            return 1;
        });

        if ($updated === 1) {
            return $permission->refresh();
        }

        $fresh = $permission->fresh();

        if ($fresh !== null && $fresh->isPending() && $fresh->isExpired()) {
            AgentRunPermission::query()
                ->whereKey($permission->id)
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

    /**
     * @param  array<string, mixed>  $option
     */
    private function resolveStatus(array $option, string $optionId): AgentPermissionStatus
    {
        $kind = strtolower((string) ($option['kind'] ?? ''));

        if (str_starts_with($kind, 'reject') || strtolower($optionId) === 'deny') {
            return AgentPermissionStatus::Denied;
        }

        return AgentPermissionStatus::Allowed;
    }
}
