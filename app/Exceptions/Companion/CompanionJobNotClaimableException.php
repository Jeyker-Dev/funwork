<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class CompanionJobNotClaimableException extends BusinessRuleException
{
    public static function expired(): self
    {
        return new self('This companion job has expired and can no longer be claimed.');
    }

    public static function alreadyHandled(): self
    {
        return new self('This companion job has already been claimed or finished.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
