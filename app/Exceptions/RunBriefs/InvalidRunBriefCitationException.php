<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;

final class InvalidRunBriefCitationException extends BusinessRuleException
{
    /**
     * @param  list<int>  $invalidIds
     */
    public static function forMessageIds(array $invalidIds): self
    {
        $formatted = implode(', ', $invalidIds);

        return new self("Cited messages [{$formatted}] do not belong to this conversation.");
    }

    public static function invalidIdentifier(): self
    {
        return new self('Cited message identifiers must be positive integers.');
    }
}
