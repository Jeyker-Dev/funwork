<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class DeviceAlreadyHasActiveRunException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This companion device already has an active agent run.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
