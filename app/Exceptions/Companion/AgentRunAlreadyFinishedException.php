<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class AgentRunAlreadyFinishedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This agent run has already finished.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
