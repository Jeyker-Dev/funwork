<?php

namespace App\Data\Companion;

use App\Models\CompanionPairing;

readonly class StartedCompanionPairingData
{
    public function __construct(
        public CompanionPairing $pairing,
        public string $plainDeviceCode,
        public string $verificationUrl,
        public int $expiresIn,
        public int $interval,
    ) {}
}
