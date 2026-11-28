<?php

namespace App\Data\Companion;

use App\Models\CompanionJob;
use Illuminate\Support\Collection;

readonly class CompanionHeartbeatResultData
{
    /**
     * @param  Collection<int, CompanionJob>  $pendingJobs
     */
    public function __construct(
        public int $heartbeatInterval,
        public Collection $pendingJobs,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toResponseArray(): array
    {
        return [
            'heartbeat_interval' => $this->heartbeatInterval,
            'jobs' => $this->pendingJobs
                ->map(static fn (CompanionJob $job): array => $job->toCompanionArray())
                ->values()
                ->all(),
        ];
    }
}
