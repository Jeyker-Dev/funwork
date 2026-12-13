<?php

namespace App\Enums;

enum TaskStepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Done = 'done';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Running => 'Running',
            self::Done => 'Done',
        };
    }

    public function chipClasses(): string
    {
        return match ($this) {
            self::Pending => 'bg-surface-low border border-ghost text-ink-muted',
            self::Running => 'bg-brand-tint border border-brand/25 text-brand-deep dark:border-blue-800 dark:text-blue-300 font-semibold',
            self::Done => 'bg-surface-low border border-ghost text-ink',
        };
    }
}
