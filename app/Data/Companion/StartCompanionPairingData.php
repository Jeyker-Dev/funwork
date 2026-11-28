<?php

namespace App\Data\Companion;

readonly class StartCompanionPairingData
{
    public const int MAX_NAME_LENGTH = 120;

    public const int MAX_PLATFORM_LENGTH = 60;

    public const int MAX_VERSION_LENGTH = 40;

    public function __construct(
        public string $deviceName,
        public string $platform,
        public string $companionVersion,
    ) {}
}
