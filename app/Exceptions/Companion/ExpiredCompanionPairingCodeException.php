<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class ExpiredCompanionPairingCodeException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This pairing code has expired. Start pairing again from your computer.');
    }
}
