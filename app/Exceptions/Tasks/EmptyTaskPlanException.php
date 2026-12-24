<?php

namespace App\Exceptions\Tasks;

use App\Exceptions\BusinessRuleException;

final class EmptyTaskPlanException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Add at least one step to the plan before confirming it.');
    }
}
