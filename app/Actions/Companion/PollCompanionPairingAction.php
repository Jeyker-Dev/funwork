<?php

namespace App\Actions\Companion;

use App\Data\Companion\CompanionPairingPollResultData;
use App\Enums\CompanionPairingStatus;
use App\Models\CompanionDevice;
use App\Models\CompanionPairing;
use Illuminate\Support\Facades\DB;

class PollCompanionPairingAction
{
    public const string RATE_LIMITER_NAME = 'companion-pairing-poll';

    public const int MAX_ATTEMPTS_PER_MINUTE = 30;

    public function __invoke(string $plainDeviceCode): CompanionPairingPollResultData
    {
        $deviceCodeHash = CompanionPairing::hashDeviceCode($plainDeviceCode);

        return DB::transaction(function () use ($deviceCodeHash): CompanionPairingPollResultData {
            $pairing = CompanionPairing::query()
                ->where('device_code_hash', $deviceCodeHash)
                ->lockForUpdate()
                ->first();

            if ($pairing === null) {
                return CompanionPairingPollResultData::expired();
            }

            if ($pairing->status === CompanionPairingStatus::Denied) {
                return CompanionPairingPollResultData::denied();
            }

            if ($pairing->status === CompanionPairingStatus::Expired || $pairing->status === CompanionPairingStatus::Consumed) {
                return CompanionPairingPollResultData::expired();
            }

            if ($pairing->isExpired()) {
                $pairing->markExpired();

                return CompanionPairingPollResultData::expired();
            }

            if ($pairing->isPending()) {
                return CompanionPairingPollResultData::pending();
            }

            if ($pairing->status === CompanionPairingStatus::Approved && $pairing->user_id !== null) {
                $plainTextToken = CompanionDevice::generatePlainTextToken();

                $device = CompanionDevice::query()->create([
                    'user_id' => $pairing->user_id,
                    'name' => $pairing->device_name,
                    'platform' => $pairing->platform,
                    'companion_version' => $pairing->companion_version,
                    'token_hash' => CompanionDevice::hashToken($plainTextToken),
                ]);

                $pairing->markConsumedBy($device);

                return CompanionPairingPollResultData::approved($device, $plainTextToken);
            }

            return CompanionPairingPollResultData::expired();
        });
    }
}
