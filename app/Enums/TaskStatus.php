<?php

namespace App\Enums;

enum TaskStatus: string
{
    case Todo = 'Todo';
    case Planning = 'Planning';
    case Doing = 'Doing';
    case Done = 'Done';

    public function dot(): string
    {
        return match ($this) {
            self::Todo => 'bg-zinc-500 dark:bg-zinc-400',
            self::Planning => 'bg-indigo-500 dark:bg-indigo-400',
            self::Doing => 'bg-yellow-500',
            self::Done => 'bg-green-500',
        };
    }

    public function columnBorder(): string
    {
        return match ($this) {
            self::Todo => 'border-zinc-300/70 dark:border-zinc-700/70',
            self::Planning => 'border-indigo-300/70 dark:border-indigo-500/40',
            self::Doing => 'border-[rgba(255,220,70,0.38)]',
            self::Done => 'border-[rgba(38,186,112,0.33)]',
        };
    }

    public function columnBg(): string
    {
        return match ($this) {
            self::Todo => 'bg-zinc-500/10 dark:bg-zinc-500/15',
            self::Planning => 'bg-indigo-500/10 dark:bg-indigo-500/15',
            self::Doing => 'bg-[rgba(255,220,70,0.17)]',
            self::Done => 'bg-[rgba(38,186,112,0.13)]',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Todo => 'border-zinc-200 bg-zinc-100 hover:bg-zinc-200 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:hover:bg-zinc-700 dark:text-zinc-300',
            self::Planning => 'border-indigo-200 bg-indigo-50 hover:bg-indigo-200 text-indigo-700 dark:border-indigo-500/30 dark:bg-indigo-500/15 dark:hover:bg-indigo-500/25 dark:text-indigo-300',
            self::Doing => 'border-yellow-200 bg-yellow-50 hover:bg-yellow-200 text-yellow-600',
            self::Done => 'border-green-200 bg-green-50 hover:bg-green-200 text-green-600',
        };
    }

    public function cardClasses(): string
    {
        return match ($this) {
            self::Todo => 'border-zinc-300/70 bg-zinc-500/15 hover:bg-zinc-500/25 dark:border-zinc-700/70 dark:bg-zinc-500/20 dark:hover:bg-zinc-500/30',
            self::Planning => 'border-indigo-300/70 bg-indigo-500/10 hover:bg-indigo-500/20 dark:border-indigo-500/40 dark:bg-indigo-500/15 dark:hover:bg-indigo-500/25',
            self::Doing => 'border-[rgba(255,220,70,0.38)] bg-[rgba(255,220,70,0.17)] hover:bg-[rgba(255,220,70,0.27)]',
            self::Done => 'border-[rgba(38,186,112,0.33)] bg-[rgba(38,186,112,0.13)] hover:bg-[rgba(38,186,112,0.23)]',
        };
    }

    public function text(): string
    {
        return match ($this) {
            self::Todo => 'text-zinc-600 dark:text-zinc-400',
            self::Planning => 'text-indigo-600 dark:text-indigo-400',
            self::Doing => 'text-yellow-500',
            self::Done => 'text-green-500',
        };
    }

    public function accent(): string
    {
        return match ($this) {
            self::Todo => 'bg-zinc-400 dark:bg-zinc-500',
            self::Planning => 'bg-indigo-400 dark:bg-indigo-400',
            self::Doing => 'bg-yellow-400',
            self::Done => 'bg-green-400',
        };
    }

    public function fluxColor(): string
    {
        return match ($this) {
            self::Todo => 'zinc',
            self::Planning => 'indigo',
            self::Doing => 'yellow',
            self::Done => 'green',
        };
    }
}
