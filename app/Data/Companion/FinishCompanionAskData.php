<?php

namespace App\Data\Companion;

use App\Enums\AiMessageStatus;

readonly class FinishCompanionAskData
{
    /**
     * @param  array<string, mixed>|null  $usage
     * @param  list<string>|null  $filesRead
     */
    public function __construct(
        public AiMessageStatus $status,
        public ?array $usage = null,
        public ?array $filesRead = null,
        public ?string $failureReason = null,
        public ?string $modelUsed = null,
        public ?int $pickupMs = null,
        public ?int $setupMs = null,
        public ?int $answerMs = null,
    ) {}
}
