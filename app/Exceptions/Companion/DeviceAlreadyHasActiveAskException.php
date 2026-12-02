<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class DeviceAlreadyHasActiveAskException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This computer is already answering another question. Wait for it to finish before starting another.');
    }
}
