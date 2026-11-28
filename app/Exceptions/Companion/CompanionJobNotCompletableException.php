<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class CompanionJobNotCompletableException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Only a claimed companion job can be completed or failed.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
