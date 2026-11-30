<?php

namespace App\Exceptions\Companion;

use App\Enums\AgentKind;
use App\Exceptions\BusinessRuleException;

final class CompanionAgentMissingException extends BusinessRuleException
{
    public static function forAgent(AgentKind $agent): self
    {
        return new self("{$agent->label()} is not detected on the selected companion device.");
    }
}
