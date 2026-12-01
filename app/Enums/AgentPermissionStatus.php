<?php

namespace App\Enums;

enum AgentPermissionStatus: string
{
    case Pending = 'pending';
    case Allowed = 'allowed';
    case Denied = 'denied';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Allowed => 'Allowed',
            self::Denied => 'Denied',
            self::Expired => 'Expired',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Pending => 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
            self::Allowed => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
            self::Denied => 'border-red-200 bg-danger-tint text-danger dark:border-red-900 dark:bg-red-950/60 dark:text-red-300',
            self::Expired => 'border-zinc-200 bg-zinc-100 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-400',
        };
    }
}
