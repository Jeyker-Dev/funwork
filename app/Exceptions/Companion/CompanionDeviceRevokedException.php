<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class CompanionDeviceRevokedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Cannot send jobs to a revoked companion device.');
    }
}
