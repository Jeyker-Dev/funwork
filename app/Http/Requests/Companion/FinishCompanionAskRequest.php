<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\CompanionHeartbeatData;
use App\Data\Companion\FinishCompanionAskData;
use App\Enums\AiMessageStatus;
use App\Models\AiMessage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FinishCompanionAskRequest extends FormRequest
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
                    AiMessageStatus::Completed->value,
                    AiMessageStatus::Failed->value,
                    AiMessageStatus::Cancelled->value,
                ]),
            ],
            'usage' => ['nullable', 'array'],
            'files_read' => ['nullable', 'array'],
            'files_read.*' => ['required', 'string', 'max:'.AiMessage::MAX_FILE_PATH_LENGTH],
            'tools_used' => ['nullable', 'array'],
            'tools_used.files_read' => ['nullable', 'array'],
            'tools_used.files_read.*' => ['required', 'string', 'max:'.AiMessage::MAX_FILE_PATH_LENGTH],
            'tools_used.mcp_calls' => ['nullable', 'array'],
            'tools_used.mcp_calls.*' => ['required', 'array'],
            'tools_used.mcp_calls.*.server' => ['required', 'string', 'max:'.AiMessage::MAX_TOOL_NAME_LENGTH],
            'tools_used.mcp_calls.*.tool' => ['required', 'string', 'max:'.AiMessage::MAX_TOOL_NAME_LENGTH],
            'tools_used.mcp_calls.*.outcome' => ['required', 'string', Rule::in(AiMessage::ALLOWED_TOOL_OUTCOMES)],
            'tools_used.commands' => ['nullable', 'array'],
            'tools_used.commands.*' => ['required', 'array'],
            'tools_used.commands.*.text' => ['required', 'string', 'max:'.AiMessage::MAX_COMMAND_TEXT_LENGTH],
            'tools_used.commands.*.outcome' => ['required', 'string', Rule::in(AiMessage::ALLOWED_TOOL_OUTCOMES)],
            'failure_reason' => ['nullable', 'string', 'max:'.AiMessage::MAX_FAILURE_REASON_LENGTH],
            'error' => ['nullable', 'string', 'max:'.AiMessage::MAX_FAILURE_REASON_LENGTH],
            'model_used' => ['nullable', 'string', 'max:'.CompanionHeartbeatData::MAX_MODEL_ID_LENGTH],
            'pickup_ms' => ['nullable', 'integer', 'min:0', 'max:'.AiMessage::MAX_TIMING_MS],
            'setup_ms' => ['nullable', 'integer', 'min:0', 'max:'.AiMessage::MAX_TIMING_MS],
            'answer_ms' => ['nullable', 'integer', 'min:0', 'max:'.AiMessage::MAX_TIMING_MS],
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

    public function toDto(): FinishCompanionAskData
    {
        /** @var array{
         *     status: string,
         *     usage?: array<string, mixed>|null,
         *     files_read?: list<string>|null,
         *     tools_used?: array<string, mixed>|null,
         *     failure_reason?: ?string,
         *     error?: ?string,
         *     model_used?: ?string,
         *     pickup_ms?: int|string|null,
         *     setup_ms?: int|string|null,
         *     answer_ms?: int|string|null,
         * } $validated
         */
        $validated = $this->validated();

        $rawReason = $validated['failure_reason'] ?? $validated['error'] ?? null;
        $failureReason = is_string($rawReason) && trim($rawReason) !== ''
            ? trim($rawReason)
            : null;

        $rawModelUsed = $validated['model_used'] ?? null;
        $modelUsed = is_string($rawModelUsed) && trim($rawModelUsed) !== ''
            ? trim($rawModelUsed)
            : null;

        return new FinishCompanionAskData(
            status: AiMessageStatus::from($validated['status']),
            usage: $validated['usage'] ?? null,
            filesRead: $validated['files_read'] ?? null,
            toolsUsed: $validated['tools_used'] ?? null,
            failureReason: $failureReason,
            modelUsed: $modelUsed,
            pickupMs: isset($validated['pickup_ms']) ? (int) $validated['pickup_ms'] : null,
            setupMs: isset($validated['setup_ms']) ? (int) $validated['setup_ms'] : null,
            answerMs: isset($validated['answer_ms']) ? (int) $validated['answer_ms'] : null,
        );
    }
}
