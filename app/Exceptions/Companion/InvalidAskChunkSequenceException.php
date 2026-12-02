<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class InvalidAskChunkSequenceException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Ask chunk sequence numbers must be strictly increasing.');
    }
}
