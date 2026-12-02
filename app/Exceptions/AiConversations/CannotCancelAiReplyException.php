<?php

namespace App\Exceptions\AiConversations;

use App\Exceptions\BusinessRuleException;

final class CannotCancelAiReplyException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Only a pending reply can be cancelled.');
    }
}
