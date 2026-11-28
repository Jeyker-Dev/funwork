<?php

namespace App\Actions\Companion;

use App\Exceptions\Companion\CompanionPairingLookupRateLimitedException;
use App\Exceptions\Companion\InvalidCompanionPairingCodeException;
use App\Models\CompanionPairing;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

class LookupCompanionPairingAction
{
    public const int MAX_ATTEMPTS_PER_MINUTE = 20;

    private const string RATE_LIMITER_PREFIX = 'companion-pairing-lookup:';

    private const int DECAY_SECONDS = 60;

    public function __invoke(User $user, string $rawCode): CompanionPairing
    {
        $rateLimitKey = self::RATE_LIMITER_PREFIX.$user->getKey();

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::MAX_ATTEMPTS_PER_MINUTE)) {
            throw CompanionPairingLookupRateLimitedException::make();
        }

        RateLimiter::hit($rateLimitKey, self::DECAY_SECONDS);

        $normalizedCode = CompanionPairing::normalizeUserCode($rawCode);

        if (strlen($normalizedCode) !== CompanionPairing::CODE_LENGTH) {
            throw InvalidCompanionPairingCodeException::make();
        }

        $pairing = CompanionPairing::query()
            ->where('user_code', $normalizedCode)
            ->first();

        if ($pairing === null || ! $pairing->isPending() || $pairing->isExpired()) {
            throw InvalidCompanionPairingCodeException::make();
        }

        return $pairing;
    }
}
