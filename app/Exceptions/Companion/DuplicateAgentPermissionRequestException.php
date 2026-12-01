<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class DuplicateAgentPermissionRequestException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('A permission request with this ACP request ID already exists for this run.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
