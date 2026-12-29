<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\FinishAgentRunData;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FinishAgentRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in([
                    AgentRunStatus::Completed->value,
                    AgentRunStatus::Failed->value,
                    AgentRunStatus::Cancelled->value,
                ]),
            ],
            'stop_reason' => ['nullable', 'string', 'max:'.AgentRun::MAX_STOP_REASON_LENGTH],
            'usage' => ['nullable', 'array'],
            'diff_stat' => ['nullable', 'array'],
            'diff' => ['nullable', 'string'],
            'failure_reason' => ['nullable', 'string', 'max:'.AgentRun::MAX_FAILURE_REASON_LENGTH],
            'contract_version' => ['nullable', 'integer', 'min:1'],
            'criteria_evidence' => ['nullable', 'array', 'max:'.AgentRun::MAX_CRITERIA],
            'criteria_evidence.*.index' => ['required', 'integer', 'min:0'],
            'criteria_evidence.*.evidence' => ['present', 'array', 'max:'.AgentRun::MAX_EVIDENCE_PER_CRITERION],
            'criteria_evidence.*.evidence.*' => ['nullable', 'string', 'max:'.AgentRun::MAX_EVIDENCE_LENGTH],
            'criteria_evidence.*.declared_not_covered' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'Finish status must be completed, failed, or cancelled.',
        ];
    }

    public function toDto(): FinishAgentRunData
    {
        /** @var array{
         *     status: string,
         *     stop_reason?: ?string,
         *     usage?: array<string, mixed>|null,
         *     diff_stat?: array<string, mixed>|null,
         *     diff?: ?string,
         *     failure_reason?: ?string,
         *     contract_version?: ?int,
         *     criteria_evidence?: list<array{index: int, evidence: list<string>, declared_not_covered?: ?bool}>|null,
         * } $validated
         */
        $validated = $this->validated();

        return new FinishAgentRunData(
            status: AgentRunStatus::from($validated['status']),
            stopReason: isset($validated['stop_reason']) && trim($validated['stop_reason']) !== ''
                ? trim($validated['stop_reason'])
                : null,
            usage: $validated['usage'] ?? null,
            diffStat: $validated['diff_stat'] ?? null,
            diff: $validated['diff'] ?? null,
            failureReason: isset($validated['failure_reason']) && trim($validated['failure_reason']) !== ''
                ? trim($validated['failure_reason'])
                : null,
            criteriaEvidence: ($validated['contract_version'] ?? 1) >= 2
                ? array_map(static fn (array $entry): array => [
                    'index' => $entry['index'],
                    'evidence' => array_values(array_filter($entry['evidence'], is_string(...))),
                    'declared_not_covered' => (bool) ($entry['declared_not_covered'] ?? false),
                ], $validated['criteria_evidence'] ?? [])
                : null,
        );
    }
}
