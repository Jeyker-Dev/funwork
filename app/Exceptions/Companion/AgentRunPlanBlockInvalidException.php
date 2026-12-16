<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class AgentRunPlanBlockInvalidException extends BusinessRuleException
{
    public static function malformed(): self
    {
        return new self('Plan steps were not updated: the step status block had an invalid format.');
    }
}
