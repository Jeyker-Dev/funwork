<?php

namespace App\Http\Requests\AgentRuns;

use App\Models\AgentRunReply;
use Illuminate\Foundation\Http\FormRequest;

class StoreAgentRunReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge([
                'body' => trim($this->input('body')),
            ]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.AgentRunReply::MAX_BODY_LENGTH],
            'mode_id' => ['nullable', 'string', 'max:'.AgentRunReply::MAX_MODE_ID_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.required' => 'Please enter a reply for the agent.',
            'body.string' => 'The reply must be text.',
            'body.max' => 'The reply may not be greater than :max characters.',
            'mode_id.string' => 'The reply mode must be text.',
            'mode_id.max' => 'The reply mode may not be greater than :max characters.',
        ];
    }
}
