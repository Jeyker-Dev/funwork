<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;

final class RunBriefNotConfirmedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Only a confirmed brief can be snapshotted for a run.');
    }
}
