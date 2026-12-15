<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;
use App\Models\RunBrief;

final class RunBriefAlreadyConfirmedException extends BusinessRuleException
{
    public static function forBrief(RunBrief $runBrief): self
    {
        return new self("Brief #{$runBrief->id} is already confirmed and cannot be modified. Create a new draft instead.");
    }
}
