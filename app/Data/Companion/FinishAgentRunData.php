<?php

namespace App\Data\Companion;

use App\Enums\AgentRunStatus;

readonly class FinishAgentRunData
{
    /**
     * @param  array<string, mixed>|null  $usage
     * @param  array<string, mixed>|null  $diffStat
     * @param  list<array{index: int, evidence: list<string>, declared_not_covered: bool}>|null  $criteriaEvidence  Null when the companion speaks contract v1
     */
    public function __construct(
        public AgentRunStatus $status,
        public ?string $stopReason = null,
        public ?array $usage = null,
        public ?array $diffStat = null,
        public ?string $diff = null,
        public ?string $failureReason = null,
        public ?array $criteriaEvidence = null,
    ) {}
}
