<?php

namespace App\Actions\Companion;

use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Models\AgentRun;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class CancelAgentRunAction
{
    public function __invoke(User $user, AgentRun $run): AgentRun
    {
        Gate::forUser($user)->authorize('cancel', $run);

        $now = now();

        $updated = AgentRun::query()
            ->whereKey($run->id)
            ->whereIn('status', AgentRunStatus::activeValues())
            ->whereNull('cancel_requested_at')
            ->update([
                'cancel_requested_at' => $now,
            ]);

        if ($updated === 1) {
            return $run->refresh();
        }

        $fresh = $run->fresh();

        if ($fresh === null || ! $fresh->isActive()) {
            throw AgentRunAlreadyFinishedException::make();
        }

        return $fresh;
    }
}
