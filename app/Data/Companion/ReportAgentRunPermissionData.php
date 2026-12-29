<?php

namespace App\Data\Companion;

readonly class ReportAgentRunPermissionData
{
    /**
     * @param  list<array{optionId: string, name: string, kind: string}>  $options
     */
    public function __construct(
        public string $acpRequestId,
        public string $title,
        public string $kind,
        public array $options,
        public ?string $folder = null,
    ) {}

    public function withFolder(?string $folder): self
    {
        return new self($this->acpRequestId, $this->title, $this->kind, $this->options, $folder);
    }
}
