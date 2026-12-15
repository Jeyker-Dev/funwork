<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class RunBriefDraftNotFoundException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Run brief not found.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_NOT_FOUND;
    }
}
