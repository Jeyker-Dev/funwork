<?php

namespace App\Actions\Companion;

use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunModeNotAllowedException;
use App\Exceptions\Companion\AgentRunNotWaitingForUserException;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SendAgentRunReplyAction
{
    public function __invoke(AgentRun $run, User $user, string $body, ?string $modeId = null): AgentRunReply
    {
        $run->loadMissing(['project', 'task']);

        Gate::forUser($user)->authorize('view', $run->project);
        Gate::forUser($user)->authorize('view', $run->task);
        Gate::forUser($user)->authorize('view', $run);

        $trimmedBody = trim($body);

        return DB::transaction(function () use ($run, $user, $trimmedBody, $modeId): AgentRunReply {
            $lockedRun = AgentRun::query()
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRun->status !== AgentRunStatus::WaitingForUser) {
                throw AgentRunNotWaitingForUserException::make();
            }

            $resolvedModeId = null;

            if ($modeId !== null) {
                $trimmedModeId = trim($modeId);

                if ($lockedRun->agent !== AgentKind::OpenCode || $trimmedModeId !== AgentRunReply::MODE_BUILD) {
                    throw AgentRunModeNotAllowedException::make();
                }

                $resolvedModeId = $trimmedModeId;
            }

            return AgentRunReply::query()->create([
                'agent_run_id' => $lockedRun->id,
                'user_id' => $user->id,
                'body' => $trimmedBody,
                'mode_id' => $resolvedModeId,
            ]);
        });
    }
}
