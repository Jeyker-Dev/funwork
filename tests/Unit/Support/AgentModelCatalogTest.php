<?php

use App\Enums\AgentKind;
use App\Enums\CompanionAgentCli;
use App\Models\CompanionDevice;
use App\Support\AgentModelCatalog;

it('parses effort and family label from model id and name', function (
    string $id,
    string $name,
    string $expectedFamily,
    ?string $expectedEffort,
    ?string $expectedEffortLabel,
) {
    $parsed = AgentModelCatalog::parse($id, $name);

    expect($parsed)->toBe([
        'id' => $id,
        'name' => $name,
        'family' => $expectedFamily,
        'effort' => $expectedEffort,
        'effortLabel' => $expectedEffortLabel,
    ]);
})->with([
    'low parenthesized' => ['gemini-4-neon-low', 'Gemini 4 Neon (Low)', 'Gemini 4 Neon', 'low', 'Low'],
    'medium parenthesized' => ['gemini-4-neon-medium', 'Gemini 4 Neon (Medium)', 'Gemini 4 Neon', 'medium', 'Medium'],
    'high parenthesized' => ['gemini-4-neon-high', 'Gemini 4 Neon (High)', 'Gemini 4 Neon', 'high', 'High'],
    'xhigh parenthesized' => ['gemini-4-neon-xhigh', 'Gemini 4 Neon (XHigh)', 'Gemini 4 Neon', 'xhigh', 'XHigh'],
    'extra high label' => ['gemini-4-hydrogen-xhigh', 'Gemini 4 Hydrogen (Extra High)', 'Gemini 4 Hydrogen', 'xhigh', 'XHigh'],
    'dash separated effort' => ['gemini-4-neon-high', 'Gemini 4 Neon - High', 'Gemini 4 Neon', 'high', 'High'],
    'space separated effort' => ['gemini-4-neon-low', 'Gemini 4 Neon Low', 'Gemini 4 Neon', 'low', 'Low'],
    'uppercase id suffix' => ['gemini-4-neon-HIGH', 'Gemini 4 Neon (high)', 'Gemini 4 Neon', 'high', 'High'],
    'model without effort suffix keeps parenthetical' => ['claude-sonnet-4', 'Claude Sonnet 4 (Preview)', 'Claude Sonnet 4 (Preview)', null, null],
    'single option without effort' => ['gpt-5-codex', 'GPT-5 Codex', 'GPT-5 Codex', null, null],
    'name identical to effort falls back to name' => ['low-low', 'Low', 'Low', 'low', 'Low'],
]);

it('groups models by family in canonical effort order and marks default and multi-effort families', function () {
    $models = [
        ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
        ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
        ['id' => 'gemini-4-neon-xhigh', 'name' => 'Gemini 4 Neon (XHigh)'],
        ['id' => 'gemini-4-neon-medium', 'name' => 'Gemini 4 Neon (Medium)'],
        ['id' => 'claude-sonnet-4', 'name' => 'Claude Sonnet 4'],
    ];

    $grouped = AgentModelCatalog::groupByFamily($models, 'gemini-4-neon-high');

    expect($grouped)->toHaveCount(2)
        ->and($grouped[0]['family'])->toBe('Gemini 4 Neon')
        ->and($grouped[0]['isDefault'])->toBeTrue()
        ->and($grouped[0]['hasMultipleEfforts'])->toBeTrue()
        ->and(array_column($grouped[0]['options'], 'effort'))->toBe(['low', 'medium', 'high', 'xhigh'])
        ->and($grouped[0]['options'][2]['isDefault'])->toBeTrue()
        ->and($grouped[1]['family'])->toBe('Claude Sonnet 4')
        ->and($grouped[1]['isDefault'])->toBeFalse()
        ->and($grouped[1]['hasMultipleEfforts'])->toBeFalse()
        ->and($grouped[1]['options'])->toHaveCount(1);
});

it('formats assistant message header labels with family, effort, and device', function () {
    $device = new CompanionDevice([
        'name' => 'MacBook-Pro',
        'agent_models' => [
            CompanionAgentCli::Antigravity->value => [
                'current_model_id' => 'gemini-4-neon-high',
                'models' => [
                    ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
                    ['id' => 'claude-sonnet-4', 'name' => 'Claude Sonnet 4'],
                ],
            ],
        ],
    ]);

    expect(AgentModelCatalog::formatHeaderLabel('gemini-4-neon-low', 'MacBook-Pro', $device))
        ->toBe('Antigravity · Gemini 4 Neon (Low) on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('claude-sonnet-4', 'MacBook-Pro', $device))
        ->toBe('Antigravity · Claude Sonnet 4 on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('gemini-4-hydrogen-medium', 'MacBook-Pro', null))
        ->toBe('Antigravity · Gemini 4 Hydrogen (Medium) on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('Antigravity', 'MacBook-Pro', $device))
        ->toBe('Antigravity on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel(null, 'MacBook-Pro', $device))
        ->toBe('Antigravity on MacBook-Pro');
});

it('formats Claude Code assistant message header labels using reported model name or raw id fallback', function () {
    $device = new CompanionDevice([
        'name' => 'MacBook-Pro',
        'agent_models' => [
            CompanionAgentCli::Antigravity->value => [
                'current_model_id' => 'haiku',
                'models' => [
                    ['id' => 'haiku', 'name' => 'Wrong Antigravity Name'],
                ],
            ],
            CompanionAgentCli::ClaudeCode->value => [
                'current_model_id' => 'haiku',
                'models' => [
                    ['id' => 'haiku', 'name' => 'Haiku 5.5'],
                ],
            ],
        ],
    ]);

    expect(AgentModelCatalog::formatHeaderLabel(null, 'MacBook-Pro', $device, AgentKind::ClaudeCode))
        ->toBe('Claude Code on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('', 'MacBook-Pro', $device, AgentKind::ClaudeCode))
        ->toBe('Claude Code on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('Antigravity', 'MacBook-Pro', $device, AgentKind::ClaudeCode))
        ->toBe('Claude Code on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('haiku', 'MacBook-Pro', $device, AgentKind::ClaudeCode))
        ->toBe('Claude Code · Haiku 5.5 on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('claude-sonnet-4-5', 'MacBook-Pro', $device, AgentKind::ClaudeCode))
        ->toBe('Claude Code · claude-sonnet-4-5 on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('haiku', 'MacBook-Pro', null, AgentKind::ClaudeCode))
        ->toBe('Claude Code · haiku on MacBook-Pro');
});

it('formats OpenCode assistant message header labels using reported model name or raw id fallback', function () {
    $device = new CompanionDevice([
        'name' => 'MacBook-Pro',
        'agent_models' => [
            CompanionAgentCli::OpenCode->value => [
                'current_model_id' => 'opencode/big-pickle',
                'models' => [
                    ['id' => 'opencode/big-pickle', 'name' => 'Big Pickle'],
                ],
            ],
        ],
    ]);

    expect(AgentModelCatalog::formatHeaderLabel(null, 'MacBook-Pro', $device, AgentKind::OpenCode))
        ->toBe('OpenCode on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('', 'MacBook-Pro', $device, AgentKind::OpenCode))
        ->toBe('OpenCode on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('Antigravity', 'MacBook-Pro', $device, AgentKind::OpenCode))
        ->toBe('OpenCode on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('opencode/big-pickle', 'MacBook-Pro', $device, AgentKind::OpenCode))
        ->toBe('OpenCode · Big Pickle on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('anthropic/claude-sonnet-4', 'MacBook-Pro', $device, AgentKind::OpenCode))
        ->toBe('OpenCode · anthropic/claude-sonnet-4 on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('opencode/big-pickle', 'MacBook-Pro', null, AgentKind::OpenCode))
        ->toBe('OpenCode · opencode/big-pickle on MacBook-Pro');
});

it('formats Codex assistant message header labels using reported model name or raw id fallback', function () {
    $device = new CompanionDevice([
        'name' => 'MacBook-Pro',
        'agent_models' => [
            CompanionAgentCli::Codex->value => [
                'current_model_id' => 'gpt-5-codex',
                'models' => [
                    ['id' => 'gpt-5-codex', 'name' => 'GPT-5 Codex'],
                ],
            ],
        ],
    ]);

    expect(AgentModelCatalog::formatHeaderLabel(null, 'MacBook-Pro', $device, AgentKind::Codex))
        ->toBe('Codex on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('', 'MacBook-Pro', $device, AgentKind::Codex))
        ->toBe('Codex on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('Antigravity', 'MacBook-Pro', $device, AgentKind::Codex))
        ->toBe('Codex on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('gpt-5-codex', 'MacBook-Pro', $device, AgentKind::Codex))
        ->toBe('Codex · GPT-5 Codex on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('o3', 'MacBook-Pro', $device, AgentKind::Codex))
        ->toBe('Codex · o3 on MacBook-Pro')
        ->and(AgentModelCatalog::formatHeaderLabel('gpt-5-codex', 'MacBook-Pro', null, AgentKind::Codex))
        ->toBe('Codex · gpt-5-codex on MacBook-Pro');
});
