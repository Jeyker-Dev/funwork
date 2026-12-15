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
