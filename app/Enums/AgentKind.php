<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';
    case ClaudeCode = 'claude-code';
    case OpenCode = 'opencode';

    public function label(): string
    {
        return match ($this) {
            self::Antigravity => 'Antigravity',
            self::ClaudeCode => 'Claude Code',
            self::OpenCode => 'OpenCode',
        };
    }

    public function toCompanionAgentCli(): CompanionAgentCli
    {
        return match ($this) {
            self::Antigravity => CompanionAgentCli::Antigravity,
            self::ClaudeCode => CompanionAgentCli::ClaudeCode,
            self::OpenCode => CompanionAgentCli::OpenCode,
        };
    }

    public function supportsAskEfforts(): bool
    {
        return match ($this) {
            self::Antigravity => false,
            self::ClaudeCode => true,
            self::OpenCode => false,
        };
    }

    public function supportsAskModels(): bool
    {
        return match ($this) {
            self::Antigravity => true,
            self::ClaudeCode => true,
            self::OpenCode => true,
        };
    }

    public function storedConversationAgent(): ?string
    {
        return match ($this) {
            self::Antigravity => null,
            self::ClaudeCode, self::OpenCode => $this->value,
        };
    }

    public function askJobAgentValue(): ?string
    {
        return $this->storedConversationAgent();
    }
}
