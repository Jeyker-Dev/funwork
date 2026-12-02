<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class AskMessageNotFoundException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Ask message not found.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_NOT_FOUND;
    }
}
