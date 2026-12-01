<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use App\Models\AgentRunEvent;

final class AgentRunEventPayloadTooLargeException extends BusinessRuleException
{
    public static function make(): self
    {
        return new self('Agent run event payload exceeds the maximum size of '.AgentRunEvent::MAX_EVENT_PAYLOAD_BYTES.' bytes.');
    }
}
