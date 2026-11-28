<?php

namespace App\Actions\Companion;

use App\Enums\CompanionPairingStatus;
use App\Exceptions\Companion\ExpiredCompanionPairingCodeException;
use App\Exceptions\Companion\InvalidCompanionPairingCodeException;
use App\Models\CompanionPairing;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ApproveCompanionPairingAction
{
    public function __invoke(User $user, string $userCode): CompanionPairing
    {
        $normalizedCode = CompanionPairing::normalizeUserCode($userCode);

        if ($normalizedCode === '') {
            throw InvalidCompanionPairingCodeException::make();
        }

        $pairing = DB::transaction(function () use ($user, $normalizedCode): ?CompanionPairing {
            $pairing = CompanionPairing::query()
                ->where('user_code', $normalizedCode)
                ->lockForUpdate()
                ->first();

            if ($pairing === null) {
                return null;
            }

            if ($pairing->status === CompanionPairingStatus::Expired) {
                return $pairing;
            }

            if (! $pairing->isPending()) {
                return null;
            }

            if ($pairing->isExpired()) {
                $pairing->markExpired();

                return $pairing;
            }

            $pairing->approveFor($user);

            return $pairing;
        });

        if ($pairing === null) {
            throw InvalidCompanionPairingCodeException::make();
        }

        if ($pairing->status === CompanionPairingStatus::Expired) {
            throw ExpiredCompanionPairingCodeException::make();
        }

        return $pairing;
    }
}
