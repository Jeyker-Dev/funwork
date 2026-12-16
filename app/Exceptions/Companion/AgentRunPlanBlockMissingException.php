<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class AgentRunPlanBlockMissingException extends BusinessRuleException
{
    public static function noResponseText(): self
    {
        return new self('Plan steps were not updated: the agent ended without a text response.');
    }

    public static function missingBlock(): self
    {
        return new self('Plan steps were not updated: no step status block was found in the final response.');
    }
}
