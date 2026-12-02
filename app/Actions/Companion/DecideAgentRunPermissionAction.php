<?php

namespace App\Actions\Companion;

use App\Actions\Companion\Support\ApplyCompanionPermissionDecision;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class DecideAgentRunPermissionAction
{
    public function __construct(
        private readonly ApplyCompanionPermissionDecision $applyDecision,
    ) {}

    public function __invoke(User $user, AgentRunPermission $permission, string $optionId): AgentRunPermission
    {
        $permission->loadMissing('agentRun');
        $run = $permission->agentRun;

        Gate::forUser($user)->authorize('decidePermission', $run);

        $targetStatus = $permission->resolveDecisionStatus($optionId);

        /** @var AgentRunPermission */
        return ($this->applyDecision)(
            permission: $permission,
            user: $user,
            optionId: $optionId,
            targetStatus: $targetStatus,
            afterUpdate: static function () use ($run): void {
                if ($run->status !== AgentRunStatus::AwaitingApproval) {
                    return;
                }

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
            },
        );
    }
}
