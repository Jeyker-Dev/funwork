<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';
    case ClaudeCode = 'claude-code';

    public function label(): string
    {
        return match ($this) {
            self::Antigravity => 'Antigravity',
            self::ClaudeCode => 'Claude Code',
        };
    }

    public function toCompanionAgentCli(): CompanionAgentCli
    {
        return match ($this) {
            self::Antigravity => CompanionAgentCli::Antigravity,
            self::ClaudeCode => CompanionAgentCli::ClaudeCode,
        };
    }

    public function supportsAskEfforts(): bool
    {
        return match ($this) {
            self::Antigravity => false,
            self::ClaudeCode => true,
        };
    }

    public function supportsAskModels(): bool
    {
        return match ($this) {
            self::Antigravity => true,
            self::ClaudeCode => false,
        };
    }

    public function storedConversationAgent(): ?string
    {
        return match ($this) {
            self::Antigravity => null,
            self::ClaudeCode => $this->value,
        };
    }

    public function askJobAgentValue(): ?string
    {
        return $this->storedConversationAgent();
    }
}
