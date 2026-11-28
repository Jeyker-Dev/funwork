<?php

use App\Support\AiReplyFormatter;
use Tests\TestCase;

uses(TestCase::class);

it('renders markdown and wraps ADR codes, task IDs, and quoted notebook page titles in source chips', function () {
    $markdown = 'See **ADR-001**, Task #12, #45, and "Authentication Architecture" for details.';

    $html = (string) AiReplyFormatter::toHtml($markdown);

    expect($html)
        ->toContain('data-source-chip')
        ->toContain('bg-brand-tint text-brand-deep dark:text-accent-content')
        ->not->toContain('orange')
        ->toContain('>ADR-001</span>')
        ->toContain('>Task #12</span>')
        ->toContain('>#45</span>')
        ->toContain('>"Authentication Architecture"</span>');
});

it('never injects raw HTML or unsafe links and keeps HTML inside quotes escaped', function () {
    $markdown = 'Hello <script>alert(1)</script> [bad](javascript:alert(1)) "<b>Not Bold</b>" and `ADR-999`';

    $html = (string) AiReplyFormatter::toHtml($markdown);

    expect($html)
        ->not->toContain('<script>')
        ->not->toContain('javascript:alert')
        ->not->toContain('<b>Not Bold</b>')
        ->toContain('<code>ADR-999</code>');
});

it('preserves UTF-8 text alongside source chips', function () {
    $html = (string) AiReplyFormatter::toHtml('Decisión sobre autenticación — ADR-001 y "Guía rápida"');

    expect($html)
        ->toContain('Decisión sobre autenticación —')
        ->toContain('>ADR-001</span>')
        ->toContain('>"Guía rápida"</span>');
});

it('does not transform references inside fenced code blocks or links', function () {
    $markdown = "```bash\n#123 ADR-001\n```\n\n[Issue](https://example.com/#123)";

    $html = (string) AiReplyFormatter::toHtml($markdown);

    expect($html)
        ->not->toContain('data-source-chip')
        ->toContain('<pre><code');
});
