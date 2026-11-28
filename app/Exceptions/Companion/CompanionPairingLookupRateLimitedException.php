<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class CompanionPairingLookupRateLimitedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Too many pairing code attempts. Please wait a minute and try again.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_TOO_MANY_REQUESTS;
    }
}
