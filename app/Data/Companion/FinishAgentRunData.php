<?php

namespace App\Data\Companion;

use App\Enums\AgentRunStatus;

readonly class FinishAgentRunData
{
    /**
     * @param  array<string, mixed>|null  $usage
     * @param  array<string, mixed>|null  $diffStat
     */
    public function __construct(
        public AgentRunStatus $status,
        public ?string $stopReason = null,
        public ?array $usage = null,
        public ?array $diffStat = null,
        public ?string $diff = null,
        public ?string $failureReason = null,
    ) {}
}
