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
        );
    }
}
