<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;

final class EmptyRunBriefException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Brief content cannot be empty.');
    }
}
