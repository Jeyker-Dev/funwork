<?php

namespace App\Exceptions\RunBriefs;

use App\Exceptions\BusinessRuleException;

final class ConversationMissingTaskException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Link this conversation to a task before generating a run brief.');
    }
}
