<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class InvalidEventSequenceException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Agent run event sequences must be strictly increasing.');
    }
}
