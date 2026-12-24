<?php

namespace App\Data\Mcp;

use Laravel\Mcp\Request;

readonly class UpdateTaskTitleData
{
    public function __construct(
        public int $taskId,
        public string $title,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $validated = $request->validate([
            'task_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
        ]);

        return new self(
            taskId: (int) $validated['task_id'],
            title: $validated['title'],
        );
    }
}
