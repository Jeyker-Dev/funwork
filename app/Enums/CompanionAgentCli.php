<?php

namespace App\Enums;

enum CompanionAgentCli: string
{
    case ClaudeCode = 'claude-code';
    case Codex = 'codex';
    case GeminiCli = 'gemini-cli';
    case Antigravity = 'antigravity';
    case OpenCode = 'opencode';

    public function label(): string
    {
        return match ($this) {
            self::ClaudeCode => 'Claude Code',
            self::Codex => 'Codex',
            self::GeminiCli => 'Gemini CLI',
            self::Antigravity => 'Antigravity',
            self::OpenCode => 'OpenCode',
        };
    }
}
