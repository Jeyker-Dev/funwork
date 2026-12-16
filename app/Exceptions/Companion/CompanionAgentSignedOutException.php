<?php

namespace App\Exceptions\Companion;

use App\Enums\AgentAuthStatus;
use App\Enums\AgentKind;
use App\Exceptions\BusinessRuleException;

final class CompanionAgentSignedOutException extends BusinessRuleException
{
    public static function forAgent(AgentKind $agent): self
    {
        return new self(AgentAuthStatus::SignedOut->blockedReason($agent->label()));
    }
}
