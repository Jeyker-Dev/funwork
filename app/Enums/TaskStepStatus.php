<?php

namespace App\Enums;

enum TaskStepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';
}
