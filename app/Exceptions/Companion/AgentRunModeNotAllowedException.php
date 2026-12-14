<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class AgentRunModeNotAllowedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This mode cannot be set for this agent run.');
    }
}
