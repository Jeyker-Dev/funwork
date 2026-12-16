<?php

use App\Enums\AgentKind;
use App\Enums\CompanionAgentCli;

it('defines OpenCode agent kind with label, companion CLI mapping, and no effort support', function (): void {
    expect(AgentKind::OpenCode->value)->toBe('opencode')
        ->and(AgentKind::OpenCode->label())->toBe('OpenCode')
        ->and(AgentKind::OpenCode->toCompanionAgentCli())->toBe(CompanionAgentCli::OpenCode)
        ->and(CompanionAgentCli::OpenCode->value)->toBe('opencode')
        ->and(CompanionAgentCli::OpenCode->label())->toBe('OpenCode')
        ->and(AgentKind::OpenCode->supportsAskEfforts())->toBeFalse()
        ->and(AgentKind::OpenCode->supportsAskModels())->toBeTrue()
        ->and(AgentKind::OpenCode->storedConversationAgent())->toBe('opencode');
});

it('defines Codex agent kind with label, companion CLI mapping, model choice, and no effort support', function (): void {
    expect(AgentKind::Codex->value)->toBe('codex')
        ->and(AgentKind::Codex->label())->toBe('Codex')
        ->and(AgentKind::Codex->toCompanionAgentCli())->toBe(CompanionAgentCli::Codex)
        ->and(CompanionAgentCli::Codex->value)->toBe('codex')
        ->and(CompanionAgentCli::Codex->label())->toBe('Codex')
        ->and(AgentKind::Codex->supportsAskEfforts())->toBeFalse()
        ->and(AgentKind::Codex->supportsAskModels())->toBeTrue()
        ->and(AgentKind::Codex->storedConversationAgent())->toBe('codex')
        ->and(AgentKind::Codex->askJobAgentValue())->toBe('codex');
});

it('reports whether each agent sends ACP plan updates natively', function (): void {
    expect(AgentKind::Antigravity->supportsAcpPlan())->toBeFalse()
        ->and(AgentKind::ClaudeCode->supportsAcpPlan())->toBeFalse()
        ->and(AgentKind::OpenCode->supportsAcpPlan())->toBeTrue()
        ->and(AgentKind::Codex->supportsAcpPlan())->toBeTrue();
});
