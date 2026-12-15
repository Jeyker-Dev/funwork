<?php

namespace App\Data\Companion;

use App\Enums\CompanionJobStatus;

readonly class FinishRunBriefDraftData
{
    /**
     * @param  list<int>|null  $sources
     */
    public function __construct(
        public CompanionJobStatus $status,
        public ?string $content = null,
        public ?array $sources = null,
        public ?string $failureReason = null,
    ) {}
}
