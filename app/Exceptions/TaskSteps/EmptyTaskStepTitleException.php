<?php

namespace App\Exceptions\TaskSteps;

use App\Exceptions\BusinessRuleException;

final class EmptyTaskStepTitleException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Step title cannot be empty.');
    }
}
