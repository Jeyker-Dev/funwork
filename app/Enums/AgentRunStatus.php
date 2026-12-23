<?php

namespace App\Enums;

enum AgentRunStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case AwaitingApproval = 'awaiting_approval';
    case WaitingForUser = 'waiting_for_user';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case ClosedForInactivity = 'closed_for_inactivity';

    /**
     * @return list<self>
     */
    public static function activeCases(): array
    {
        return [
            self::Pending,
            self::Running,
            self::AwaitingApproval,
            self::WaitingForUser,
        ];
    }

    /**
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::activeCases());
    }

    public function isActive(): bool
    {
        return in_array($this, self::activeCases(), true);
    }

    public function isTerminal(): bool
    {
        return ! $this->isActive();
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Running => 'Running',
            self::AwaitingApproval => 'Waiting for approval',
            self::WaitingForUser => 'Waiting for you',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
            self::ClosedForInactivity => 'Closed for inactivity',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Pending => 'border-zinc-200 bg-zinc-100 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
            self::Running => 'border-blue-200 bg-brand-tint text-brand-deep dark:border-blue-800 dark:bg-blue-950/60 dark:text-blue-300',
            self::AwaitingApproval => 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
            self::WaitingForUser => 'border-indigo-200 bg-indigo-50 text-indigo-800 dark:border-indigo-800 dark:bg-indigo-950/60 dark:text-indigo-300',
            self::Completed => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
            self::Failed => 'border-red-200 bg-danger-tint text-danger dark:border-red-900 dark:bg-red-950/60 dark:text-red-300',
            self::Cancelled => 'border-zinc-200 bg-zinc-100 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-400',
            self::ClosedForInactivity => 'border-orange-200 bg-orange-50 text-orange-800 dark:border-orange-900 dark:bg-orange-950/60 dark:text-orange-300',
        };
    }

    public function dotClasses(): string
    {
        return match ($this) {
            self::Pending => 'bg-zinc-500',
            self::Running => 'bg-brand',
            self::AwaitingApproval => 'bg-amber-500',
            self::WaitingForUser => 'bg-indigo-500',
            self::Completed => 'bg-emerald-500',
            self::Failed => 'bg-red-500',
            self::Cancelled => 'bg-zinc-400',
            self::ClosedForInactivity => 'bg-orange-500',
        };
    }
}
