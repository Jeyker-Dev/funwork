<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;

final class ProjectNotLinkedToDeviceException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This project is not linked on the selected companion device.');
    }
}
