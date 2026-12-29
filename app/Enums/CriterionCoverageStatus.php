<?php

namespace App\Enums;

enum CriterionCoverageStatus: string
{
    case Covered = 'covered';
    case NotCovered = 'not_covered';
    case NoEvidence = 'no_evidence';

    public function label(): string
    {
        return match ($this) {
            self::Covered => __('Cubierto'),
            self::NotCovered => __('No cubierto'),
            self::NoEvidence => __('Sin evidencia'),
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Covered => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
            self::NotCovered => 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
            self::NoEvidence => 'border-zinc-200 bg-zinc-100 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-400',
        };
    }
}
