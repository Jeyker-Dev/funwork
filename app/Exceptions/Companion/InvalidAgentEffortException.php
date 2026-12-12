<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class InvalidAgentEffortException extends BusinessRuleException
{
    public static function notAvailableOnDevice(): self
    {
        return new self('The selected effort is not available on this device.');
    }
}
