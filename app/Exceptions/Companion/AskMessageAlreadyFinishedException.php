<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class AskMessageAlreadyFinishedException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This ask reply has already finished.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
