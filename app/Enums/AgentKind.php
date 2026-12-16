<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';
    case ClaudeCode = 'claude-code';
    case OpenCode = 'opencode';
    case Codex = 'codex';

    public function label(): string
    {
        return match ($this) {
            self::Antigravity => 'Antigravity',
            self::ClaudeCode => 'Claude Code',
            self::OpenCode => 'OpenCode',
            self::Codex => 'Codex',
        };
    }

    public function toCompanionAgentCli(): CompanionAgentCli
    {
        return match ($this) {
            self::Antigravity => CompanionAgentCli::Antigravity,
            self::ClaudeCode => CompanionAgentCli::ClaudeCode,
            self::OpenCode => CompanionAgentCli::OpenCode,
            self::Codex => CompanionAgentCli::Codex,
        };
    }

    public function supportsAskEfforts(): bool
    {
        return match ($this) {
            self::Antigravity => false,
            self::ClaudeCode => true,
            self::OpenCode, self::Codex => false,
        };
    }

    public function supportsAskModels(): bool
    {
        return match ($this) {
            self::Antigravity => true,
            self::ClaudeCode => true,
            self::OpenCode, self::Codex => true,
        };
    }

    public function storedConversationAgent(): ?string
    {
        return match ($this) {
            self::Antigravity => null,
            self::ClaudeCode, self::OpenCode, self::Codex => $this->value,
        };
    }

    public function askJobAgentValue(): ?string
    {
        return $this->storedConversationAgent();
    }

    public function supportsAcpPlan(): bool
    {
        return match ($this) {
            self::OpenCode, self::Codex => true,
            self::Antigravity, self::ClaudeCode => false,
        };
    }
}
