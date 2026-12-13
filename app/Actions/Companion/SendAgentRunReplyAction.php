<?php

namespace App\Actions\Companion;

use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunNotWaitingForUserException;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SendAgentRunReplyAction
{
    public function __invoke(AgentRun $run, User $user, string $body): AgentRunReply
    {
        $run->loadMissing(['project', 'task']);

        Gate::forUser($user)->authorize('view', $run->project);
        Gate::forUser($user)->authorize('view', $run->task);
        Gate::forUser($user)->authorize('view', $run);

        $trimmedBody = trim($body);

        return DB::transaction(function () use ($run, $user, $trimmedBody): AgentRunReply {
            $lockedRun = AgentRun::query()
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRun->status !== AgentRunStatus::WaitingForUser) {
                throw AgentRunNotWaitingForUserException::make();
            }

            return AgentRunReply::query()->create([
                'agent_run_id' => $lockedRun->id,
                'user_id' => $user->id,
                'body' => $trimmedBody,
            ]);
        });
    }
}
