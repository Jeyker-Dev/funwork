<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class CompanionDeviceOfflineException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('The companion device is offline.');
    }
}
