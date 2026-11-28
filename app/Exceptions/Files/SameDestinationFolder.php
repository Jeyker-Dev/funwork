<?php

namespace App\Exceptions\Files;

use App\Exceptions\BusinessRuleException;

final class SameDestinationFolder extends BusinessRuleException
{
    public static function create(): self
    {
        return new self('Source and target directories are identical.');
    }
}
