<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;

final class RunBriefTaskMismatchException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('The confirmed brief does not belong to this run\'s task.');
    }
}
