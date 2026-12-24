<?php

namespace App\Exceptions\Tasks;

use App\Exceptions\BusinessRuleException;

final class TaskPlanNotConfirmedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Confirm the task plan before starting a run.');
    }
}
