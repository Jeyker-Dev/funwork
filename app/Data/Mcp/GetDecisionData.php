<?php

namespace App\Data\Mcp;

use Laravel\Mcp\Request;

readonly class GetDecisionData
{
    public function __construct(
        public int $decisionId,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $validated = $request->validate([
            'decision_id' => ['required', 'integer'],
        ]);

        return new self(
            decisionId: (int) $validated['decision_id'],
        );
    }
}
