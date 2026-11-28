<?php

namespace App\Http\Requests\Companion;

use App\Models\CompanionJob;
use Illuminate\Foundation\Http\FormRequest;

class FailCompanionJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:'.CompanionJob::MAX_FAILURE_REASON_LENGTH],
            'error_code' => ['nullable', 'string', 'max:'.CompanionJob::MAX_ERROR_CODE_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'A failure reason is required.',
        ];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }

    public function errorCode(): ?string
    {
        $code = $this->validated('error_code');

        return is_string($code) && trim($code) !== '' ? trim($code) : null;
    }
}
