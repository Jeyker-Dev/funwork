<?php

namespace App\Exceptions\Companion;

use App\Exceptions\BusinessRuleException;
use App\Models\AiMessage;

final class AskChunkPayloadTooLargeException extends BusinessRuleException
{
    public static function requestTooLarge(): self
    {
        return new self('Ask chunk request exceeds the maximum size of '.AiMessage::MAX_CHUNK_REQUEST_BYTES.' bytes.');
    }

    public static function messageTooLarge(): self
    {
        return new self('Ask reply exceeds the maximum size of '.AiMessage::MAX_CONTENT_BYTES.' bytes.');
    }
}
