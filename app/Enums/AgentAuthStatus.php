<?php

namespace App\Enums;

enum AgentAuthStatus: string
{
    case SignedIn = 'signed_in';
    case SignedOut = 'signed_out';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::SignedIn => 'Signed in',
            self::SignedOut => 'Not signed in',
        };
    }

    public function blockedReason(string $agentLabel): string
    {
        return match ($this) {
            self::SignedIn => '',
            self::SignedOut => "{$agentLabel} is not signed in on this computer. Sign in on the device to use it.",
        };
    }
}
