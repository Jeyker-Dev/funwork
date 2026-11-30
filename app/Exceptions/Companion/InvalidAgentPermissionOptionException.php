<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class InvalidAgentPermissionOptionException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('The selected option is not valid for this permission request.');
    }
}
