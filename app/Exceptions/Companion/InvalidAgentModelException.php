<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class InvalidAgentModelException extends BusinessRuleException
{
    public static function notAvailableOnDevice(): self
    {
        return new self('The selected model is not available on this device.');
    }
}
