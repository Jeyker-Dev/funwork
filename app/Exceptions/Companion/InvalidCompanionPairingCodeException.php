<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class InvalidCompanionPairingCodeException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('The pairing code is invalid or no longer available.');
    }
}
