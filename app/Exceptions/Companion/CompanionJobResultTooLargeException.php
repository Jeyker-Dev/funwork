<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use App\Models\CompanionJob;

final class CompanionJobResultTooLargeException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Companion job result exceeds the maximum size of '.CompanionJob::MAX_RESULT_BYTES.' bytes.');
    }
}
