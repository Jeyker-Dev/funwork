<?php

namespace App\Actions\Companion;

use App\Data\Companion\StartCompanionPairingData;
use App\Data\Companion\StartedCompanionPairingData;
use App\Enums\CompanionPairingStatus;
use App\Models\CompanionPairing;
use RuntimeException;

class StartCompanionPairingAction
{
    public const string RATE_LIMITER_NAME = 'companion-pairing-start';

    public const int MAX_ATTEMPTS_PER_MINUTE = 10;

    private const int MAX_CODE_GENERATION_ATTEMPTS = 5;

    private const int SECONDS_PER_MINUTE = 60;

    public function __invoke(StartCompanionPairingData $input): StartedCompanionPairingData
    {
        $userCode = $this->generateUniqueUserCode();
        $plainDeviceCode = CompanionPairing::generateDeviceCode();

        $pairing = CompanionPairing::query()->create([
            'user_code' => $userCode,
            'device_code_hash' => CompanionPairing::hashDeviceCode($plainDeviceCode),
            'device_name' => $input->deviceName,
            'platform' => $input->platform,
            'companion_version' => $input->companionVersion,
            'status' => CompanionPairingStatus::Pending,
            'expires_at' => now()->addMinutes(CompanionPairing::TTL_MINUTES),
        ]);

        return new StartedCompanionPairingData(
            pairing: $pairing,
            plainDeviceCode: $plainDeviceCode,
            verificationUrl: route('companion.pair'),
            expiresIn: CompanionPairing::TTL_MINUTES * self::SECONDS_PER_MINUTE,
            interval: CompanionPairing::POLL_INTERVAL_SECONDS,
        );
    }

    private function generateUniqueUserCode(): string
    {
        for ($attempt = 0; $attempt < self::MAX_CODE_GENERATION_ATTEMPTS; $attempt++) {
            $candidate = CompanionPairing::generateUserCode();

            if (! CompanionPairing::query()->where('user_code', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to generate a unique companion pairing code.');
    }
}
