<?php

namespace App\Enums;

enum PlanRiskCategory: string
{
    case None = 'none';
    case Large = 'large';
    case Data = 'data';
    case Security = 'security';
    case PublicContracts = 'public_contracts';
    case Concurrency = 'concurrency';
    case DeliveryEnvironment = 'delivery_environment';
    case Untested = 'untested';

    public function requiresAcknowledgement(): bool
    {
        return $this !== self::None;
    }

    public function label(): string
    {
        return match ($this) {
            self::None => 'Small task, no risk',
            self::Large => 'Large task',
            self::Data => 'Data or irreversible effects',
            self::Security => 'Security',
            self::PublicContracts => 'Public contracts',
            self::Concurrency => 'Concurrency',
            self::DeliveryEnvironment => 'Delivery or environment',
            self::Untested => 'No test would catch a regression',
        };
    }
}
