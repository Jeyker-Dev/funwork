<?php

namespace App\Data\Companion;

readonly class CompanionHeartbeatData
{
    public const int MAX_VERSION_LENGTH = 40;

    public const int MAX_AGENTS_COUNT = 4;

    public const int MAX_AGENT_VERSION_LENGTH = 60;

    /**
     * @param  list<array{name: string, version: string}>  $agents
     */
    public function __construct(
        public string $companionVersion,
        public array $agents,
    ) {}
}
