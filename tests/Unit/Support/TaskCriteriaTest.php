<?php

use App\Support\TaskCriteria;

it('returns no criteria when the description is empty or has no checklist', function (?string $description) {
    expect(TaskCriteria::fromMarkdown($description))->toBe([]);
})->with([
    'null' => [null],
    'empty' => [''],
    'plain text' => ["Just prose\n- a bullet without a box"],
]);

it('parses checked and unchecked lines in order', function () {
    $criteria = TaskCriteria::fromMarkdown("Intro\n- [ ] First **one**\n- [x] Second\n* [X] Third `code`\n1. [ ] Fourth");

    expect(array_map(fn ($c) => [$c->text, $c->checked], $criteria))->toBe([
        ['First one', false],
        ['Second', true],
        ['Third code', true],
        ['Fourth', false],
    ]);
});

it('ignores checklist lines inside code fences', function () {
    $criteria = TaskCriteria::fromMarkdown("```\n- [ ] hidden\n```\n- [ ] visible");

    expect($criteria)->toHaveCount(1)
        ->and($criteria[0]->text)->toBe('visible')
        ->and($criteria[0]->index)->toBe(0);
});
