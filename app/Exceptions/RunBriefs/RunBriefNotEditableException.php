<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;

final class RunBriefNotEditableException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Only an active draft brief can be edited.');
    }
}
