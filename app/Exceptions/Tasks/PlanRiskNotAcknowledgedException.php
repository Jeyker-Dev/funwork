<?php

namespace App\Exceptions\Tasks;

use App\Enums\PlanRiskCategory;
use App\Exceptions\BusinessRuleException;

final class PlanRiskNotAcknowledgedException extends BusinessRuleException
{
    public static function forCategory(PlanRiskCategory $category): self
    {
        return new self("Acknowledge the risk ({$category->label()}) before confirming the plan.");
    }
}
