<?php

namespace App\Exceptions\AiConversations;

use App\Exceptions\BusinessRuleException;

final class CannotEditAiMessageException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Only the latest question can be edited.');
    }
}
