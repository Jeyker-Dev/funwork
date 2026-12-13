<?php

namespace App\Enums;

enum AcpPlanEntryStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Completed = 'completed';

    public function toTaskStepStatus(): TaskStepStatus
    {
        return match ($this) {
            self::Pending => TaskStepStatus::Pending,
            self::InProgress => TaskStepStatus::Running,
            self::Completed => TaskStepStatus::Done,
        };
    }
}
