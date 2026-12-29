<?php

namespace App\Enums;

enum CriterionCoverageStatus: string
{
    case Covered = 'covered';
    case NotCovered = 'not_covered';
    case NoEvidence = 'no_evidence';
}
