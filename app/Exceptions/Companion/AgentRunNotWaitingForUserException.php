<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class AgentRunNotWaitingForUserException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This agent run is not waiting for a reply.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
