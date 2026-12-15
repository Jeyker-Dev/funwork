<?php

namespace App\Exceptions\AiConversations;

use App\Exceptions\BusinessRuleException;

final class TaskDoesNotBelongToProjectException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('This task does not belong to the selected project.');
    }
}
