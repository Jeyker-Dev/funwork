<?php

namespace App\Enums;

enum CompanionJobStatus: string
{
    case Pending = 'pending';
    case Claimed = 'claimed';
    case Completed = 'completed';
    case Failed = 'failed';
    case Expired = 'expired';
}
