<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\ReportAgentRunPermissionData;
use App\Models\AgentRunPermission;
use Illuminate\Foundation\Http\FormRequest;

class ReportAgentRunPermissionRequest extends FormRequest
{
    private const int MAX_OPTION_ID_LENGTH = 128;

    private const int MAX_OPTION_NAME_LENGTH = 255;

    private const int MAX_OPTION_KIND_LENGTH = 64;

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
            'acp_request_id' => ['required', 'string', 'max:'.AgentRunPermission::MAX_ACP_REQUEST_ID_LENGTH],
            'title' => ['required', 'string', 'max:'.AgentRunPermission::MAX_TITLE_LENGTH],
            'kind' => ['required', 'string', 'max:'.AgentRunPermission::MAX_KIND_LENGTH],
            'options' => ['required', 'array', 'min:1', 'max:'.AgentRunPermission::MAX_OPTIONS_COUNT],
            'options.*' => ['required', 'array'],
            'options.*.optionId' => ['required', 'string', 'distinct', 'max:'.self::MAX_OPTION_ID_LENGTH],
            'options.*.name' => ['required', 'string', 'max:'.self::MAX_OPTION_NAME_LENGTH],
            'options.*.kind' => ['required', 'string', 'max:'.self::MAX_OPTION_KIND_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'acp_request_id.required' => 'An ACP request ID is required.',
            'title.required' => 'A permission title is required.',
            'kind.required' => 'A permission kind is required.',
            'options.required' => 'At least one permission option is required.',
            'options.*.optionId.distinct' => 'Permission option IDs must be unique.',
        ];
    }

    public function toDto(): ReportAgentRunPermissionData
    {
        /** @var array{
         *     acp_request_id: string,
         *     title: string,
         *     kind: string,
         *     options: list<array{optionId: string, name: string, kind: string}>,
         * } $validated
         */
        $validated = $this->validated();

        $options = array_map(
            static fn (array $option): array => [
                'optionId' => trim($option['optionId']),
                'name' => trim($option['name']),
                'kind' => trim($option['kind']),
            ],
            $validated['options'],
        );

        return new ReportAgentRunPermissionData(
            acpRequestId: trim($validated['acp_request_id']),
            title: trim($validated['title']),
            kind: trim($validated['kind']),
            options: array_values($options),
        );
    }
}
