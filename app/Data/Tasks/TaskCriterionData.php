<?php

namespace App\Data\Tasks;

readonly class TaskCriterionData
{
    public function __construct(
        public int $index,
        public string $text,
        public bool $checked,
    ) {}
}
