<?php

namespace App\Data\Companion;

readonly class CompanionHeartbeatData
{
    public const int MAX_VERSION_LENGTH = 40;

    public const int MAX_AGENTS_COUNT = 4;

    public const int MAX_AGENT_VERSION_LENGTH = 60;

    public const int MAX_LINKED_PROJECT_IDS = 200;

    public const int MAX_MODELS_PER_AGENT = 50;

    public const int MAX_MODEL_ID_LENGTH = 100;

    public const int MAX_MODEL_NAME_LENGTH = 120;

    /**
     * @param  list<array{
     *     name: string,
     *     version: string,
     *     has_models?: bool,
     *     models?: list<array{id: string, name: string}>,
     *     has_current_model_id?: bool,
     *     current_model_id?: ?string,
     * }>  $agents
     * @param  list<int>|null  $linkedProjectIds
     */
    public function __construct(
        public string $companionVersion,
        public array $agents,
        public ?array $linkedProjectIds = null,
    ) {}
}
