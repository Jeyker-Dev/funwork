<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\FinishRunBriefDraftData;
use App\Enums\CompanionJobStatus;
use App\Models\AiMessage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FinishRunBriefDraftRequest extends FormRequest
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
                    CompanionJobStatus::Completed->value,
                    CompanionJobStatus::Failed->value,
                ]),
            ],
            'content' => ['required_if:status,'.CompanionJobStatus::Completed->value, 'string'],
            'sources' => ['nullable', 'array'],
            'sources.*' => ['required', 'integer', 'min:1'],
            'failure_reason' => [
                'required_if:status,'.CompanionJobStatus::Failed->value,
                'string',
                'max:'.AiMessage::MAX_FAILURE_REASON_LENGTH,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.in' => 'Finish status must be completed or failed.',
        ];
    }

    public function toDto(): FinishRunBriefDraftData
    {
        /** @var array{status: string, content?: ?string, sources?: ?list<int>, failure_reason?: ?string} $validated */
        $validated = $this->validated();

        return new FinishRunBriefDraftData(
            status: CompanionJobStatus::from($validated['status']),
            content: $validated['content'] ?? null,
            sources: $validated['sources'] ?? null,
            failureReason: $validated['failure_reason'] ?? null,
        );
    }
}
