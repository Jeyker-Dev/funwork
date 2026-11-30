<?php

namespace App\Data\Companion;

readonly class CompanionHeartbeatData
{
    public const int MAX_VERSION_LENGTH = 40;

    public const int MAX_AGENTS_COUNT = 4;

    public const int MAX_AGENT_VERSION_LENGTH = 60;

    public const int MAX_LINKED_PROJECT_IDS = 200;

    /**
     * @param  list<array{name: string, version: string}>  $agents
     * @param  list<int>|null  $linkedProjectIds
     */
    public function __construct(
        public string $companionVersion,
        public array $agents,
        public ?array $linkedProjectIds = null,
    ) {}
}
