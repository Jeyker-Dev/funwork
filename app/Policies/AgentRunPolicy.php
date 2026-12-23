<?php

namespace App\Policies;

use App\Models\AgentRun;
use App\Models\User;

class AgentRunPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, AgentRun $agentRun): bool
    {
        return $agentRun->user_id === $user->id;
    }

    public function decidePermission(User $user, AgentRun $agentRun): bool
    {
        return $agentRun->user_id === $user->id;
    }

    public function cancel(User $user, AgentRun $agentRun): bool
    {
        return $agentRun->user_id === $user->id;
    }

    public function finish(User $user, AgentRun $agentRun): bool
    {
        return $agentRun->user_id === $user->id;
    }
}
