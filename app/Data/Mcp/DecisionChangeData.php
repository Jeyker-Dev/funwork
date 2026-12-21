<?php

namespace App\Data\Mcp;

use App\Data\Decisions\DecisionData;
use App\Enums\DecisionStatus;
use App\Models\Decision;
use App\Models\User;
use App\Support\DateHelper;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

readonly class DecisionChangeData
{
    public function __construct(
        public int $decisionId,
        public ?string $title,
        public ?DecisionStatus $status,
        public ?string $context,
        public ?string $decision,
        public ?string $consequences,
        public bool $hasDecidedAt,
        public ?CarbonInterface $decidedAt,
        public bool $hasSupersededById,
        public ?int $supersededById,
        public bool $confirmed,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $validated = $request->validate([
            'decision_id' => ['required', 'integer'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'status' => ['sometimes', 'required', 'string', Rule::enum(DecisionStatus::class)],
            'context' => ['sometimes', 'required', 'string'],
            'decision' => ['sometimes', 'required', 'string'],
            'consequences' => ['sometimes', 'required', 'string'],
            'decided_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'superseded_by_id' => ['sometimes', 'nullable', 'integer'],
            'confirmed' => ['sometimes', 'boolean'],
        ]);

        return new self(
            decisionId: (int) $validated['decision_id'],
            title: $validated['title'] ?? null,
            status: isset($validated['status']) ? DecisionStatus::from($validated['status']) : null,
            context: $validated['context'] ?? null,
            decision: $validated['decision'] ?? null,
            consequences: $validated['consequences'] ?? null,
            hasDecidedAt: array_key_exists('decided_at', $validated),
            decidedAt: filled($validated['decided_at'] ?? null) ? Carbon::parse($validated['decided_at']) : null,
            hasSupersededById: array_key_exists('superseded_by_id', $validated),
            supersededById: isset($validated['superseded_by_id']) ? (int) $validated['superseded_by_id'] : null,
            confirmed: ($validated['confirmed'] ?? false) === true,
        );
    }

    public function toDecisionData(Decision $existing, User $user): DecisionData
    {
        $status = $this->status ?? $existing->status;

        $decidedAt = match (true) {
            $this->hasDecidedAt => $this->decidedAt,
            $existing->decided_at !== null => $existing->decided_at,
            $status !== DecisionStatus::Proposed => Carbon::parse(DateHelper::userToday($user)),
            default => null,
        };

        $supersededById = $this->hasSupersededById
            ? $this->supersededById
            : $existing->superseded_by_id;

        return new DecisionData(
            title: $this->title ?? $existing->title,
            status: $status,
            context: $this->context ?? $existing->context,
            decision: $this->decision ?? $existing->decision,
            consequences: $this->consequences ?? $existing->consequences,
            decidedAt: $decidedAt,
            supersededById: $supersededById,
        );
    }
}
