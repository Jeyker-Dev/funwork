<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use Symfony\Component\HttpFoundation\Response;

final class CompanionJobNotFoundException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Companion job not found.');
    }

    protected function statusCode(): int
    {
        return Response::HTTP_NOT_FOUND;
    }
}
