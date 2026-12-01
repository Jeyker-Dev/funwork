<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class AgentPermissionAlreadyDecidedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This permission request has already been decided.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
