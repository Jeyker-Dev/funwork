<?php

use App\Enums\TaskStatus;

test('dot returns expected classes for each status', function () {
    expect(TaskStatus::Todo->dot())->toBe('bg-zinc-500 dark:bg-zinc-400')
        ->and(TaskStatus::Doing->dot())->toBe('bg-yellow-500')
        ->and(TaskStatus::Done->dot())->toBe('bg-green-500');
});

test('columnBorder returns expected classes for each status', function () {
    expect(TaskStatus::Todo->columnBorder())->toBe('border-zinc-300/70 dark:border-zinc-700/70')
        ->and(TaskStatus::Doing->columnBorder())->toBe('border-[rgba(255,220,70,0.38)]')
        ->and(TaskStatus::Done->columnBorder())->toBe('border-[rgba(38,186,112,0.33)]');
});

test('columnBg returns expected classes for each status', function () {
    expect(TaskStatus::Todo->columnBg())->toBe('bg-zinc-500/10 dark:bg-zinc-500/15')
        ->and(TaskStatus::Doing->columnBg())->toBe('bg-[rgba(255,220,70,0.17)]')
        ->and(TaskStatus::Done->columnBg())->toBe('bg-[rgba(38,186,112,0.13)]');
});

test('badge returns expected classes for each status', function () {
    expect(TaskStatus::Todo->badge())->toBe('border-zinc-200 bg-zinc-100 hover:bg-zinc-200 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:hover:bg-zinc-700 dark:text-zinc-300')
        ->and(TaskStatus::Doing->badge())->toBe('border-yellow-200 bg-yellow-50 hover:bg-yellow-200 text-yellow-600')
        ->and(TaskStatus::Done->badge())->toBe('border-green-200 bg-green-50 hover:bg-green-200 text-green-600');
});

test('cardClasses returns expected classes for each status', function () {
    expect(TaskStatus::Todo->cardClasses())->toBe('border-zinc-300/70 bg-zinc-500/15 hover:bg-zinc-500/25 dark:border-zinc-700/70 dark:bg-zinc-500/20 dark:hover:bg-zinc-500/30')
        ->and(TaskStatus::Doing->cardClasses())->toBe('border-[rgba(255,220,70,0.38)] bg-[rgba(255,220,70,0.17)] hover:bg-[rgba(255,220,70,0.27)]')
        ->and(TaskStatus::Done->cardClasses())->toBe('border-[rgba(38,186,112,0.33)] bg-[rgba(38,186,112,0.13)] hover:bg-[rgba(38,186,112,0.23)]');
});

test('text returns expected classes for each status', function () {
    expect(TaskStatus::Todo->text())->toBe('text-zinc-600 dark:text-zinc-400')
        ->and(TaskStatus::Doing->text())->toBe('text-yellow-500')
        ->and(TaskStatus::Done->text())->toBe('text-green-500');
});

test('accent returns expected classes for each status', function () {
    expect(TaskStatus::Todo->accent())->toBe('bg-zinc-400 dark:bg-zinc-500')
        ->and(TaskStatus::Doing->accent())->toBe('bg-yellow-400')
        ->and(TaskStatus::Done->accent())->toBe('bg-green-400');
});

test('fluxColor returns expected literal color for each status', function () {
    expect(TaskStatus::Todo->fluxColor())->toBe('zinc')
        ->and(TaskStatus::Doing->fluxColor())->toBe('yellow')
        ->and(TaskStatus::Done->fluxColor())->toBe('green');
});

test('Todo status never returns orange or amber classes', function () {
    $values = [
        TaskStatus::Todo->dot(),
        TaskStatus::Todo->columnBorder(),
        TaskStatus::Todo->columnBg(),
        TaskStatus::Todo->badge(),
        TaskStatus::Todo->cardClasses(),
        TaskStatus::Todo->text(),
        TaskStatus::Todo->accent(),
        TaskStatus::Todo->fluxColor(),
    ];

    foreach ($values as $value) {
        expect($value)
            ->not->toContain('orange')
            ->not->toContain('amber')
            ->not->toContain('255,128,64');
    }
});

test('cases keep the board order with Planning between Todo and Doing', function () {
    expect(array_map(fn (TaskStatus $status): string => $status->value, TaskStatus::cases()))
        ->toBe(['Todo', 'Planning', 'Doing', 'Done']);
});

test('Planning uses the indigo accent', function () {
    expect(TaskStatus::Planning->dot())->toBe('bg-indigo-500 dark:bg-indigo-400')
        ->and(TaskStatus::Planning->fluxColor())->toBe('indigo');
});
