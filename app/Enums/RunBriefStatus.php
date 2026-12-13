<?php

namespace App\Enums;

enum RunBriefStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Failed = 'failed';

    public function isDraft(): bool
    {
        return $this === self::Draft;
    }

    public function isConfirmed(): bool
    {
        return $this === self::Confirmed;
    }

    public function isFailed(): bool
    {
        return $this === self::Failed;
    }
}
