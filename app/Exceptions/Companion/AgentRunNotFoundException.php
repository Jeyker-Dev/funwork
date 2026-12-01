<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class AgentRunNotFoundException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Agent run not found.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_NOT_FOUND;
    }
}
