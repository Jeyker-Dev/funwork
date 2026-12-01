<?php

namespace App\Enums;

enum AgentKind: string
{
    case Antigravity = 'antigravity';

    public function label(): string
    {
        return match ($this) {
            self::Antigravity => 'Antigravity',
        };
    }

    public function toCompanionAgentCli(): CompanionAgentCli
    {
        return match ($this) {
            self::Antigravity => CompanionAgentCli::Antigravity,
        };
    }
}
