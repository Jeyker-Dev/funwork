<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\CompanionHeartbeatData;
use App\Enums\AgentAuthStatus;
use App\Support\AgentModelCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CompanionHeartbeatRequest extends FormRequest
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
            'companion_version' => ['required', 'string', 'max:'.CompanionHeartbeatData::MAX_VERSION_LENGTH],
            'agents' => ['nullable', 'array', 'max:'.CompanionHeartbeatData::MAX_AGENTS_COUNT],
            'agents.*' => ['required', 'array'],
            'agents.*.name' => ['required', 'string', 'distinct', 'regex:'.CompanionHeartbeatData::AGENT_NAME_PATTERN],
            'agents.*.version' => ['required', 'string', 'max:'.CompanionHeartbeatData::MAX_AGENT_VERSION_LENGTH],
            'agents.*.capabilities' => ['sometimes', 'nullable', 'array', 'max:'.CompanionHeartbeatData::MAX_AGENT_CAPABILITIES],
            'agents.*.capabilities.*' => ['string', Rule::in(CompanionHeartbeatData::KNOWN_AGENT_CAPABILITIES)],
            'agents.*.auth_status' => ['sometimes', 'nullable', 'string', Rule::in(AgentAuthStatus::values())],
            'agents.*.models' => ['sometimes', 'nullable', 'array'],
            'agents.*.current_model_id' => ['sometimes', 'nullable'],
            'agents.*.efforts' => ['sometimes', 'nullable', 'array'],
            'agents.*.current_effort_id' => ['sometimes', 'nullable'],
            'linked_project_ids' => ['nullable', 'array', 'max:'.CompanionHeartbeatData::MAX_LINKED_PROJECT_IDS],
            'linked_project_ids.*' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'companion_version.required' => 'The companion version is required for heartbeat updates.',
            'agents.max' => 'Too many agent CLIs were reported.',
            'agents.*.name.regex' => 'Agent CLI names must be lowercase letters, digits and hyphens.',
            'agents.*.capabilities.array' => 'Agent capabilities must be a list.',
            'agents.*.capabilities.*.in' => 'Unsupported agent capability.',
            'agents.*.auth_status.string' => 'Agent auth status must be text.',
            'agents.*.auth_status.in' => 'Unsupported agent auth status.',
            'agents.*.name.distinct' => 'Duplicate agent CLI entries are not allowed.',
            'agents.*.version.required' => 'Each detected agent CLI must include a version.',
            'linked_project_ids.array' => 'Linked project IDs must be an array of integers.',
            'linked_project_ids.*.integer' => 'Each linked project ID must be a positive integer.',
            'linked_project_ids.*.min' => 'Each linked project ID must be a positive integer.',
        ];
    }

    public function toDto(): CompanionHeartbeatData
    {
        /** @var array{
         *     companion_version: string,
         *     agents?: list<array{
         *         name: string,
         *         version: string,
         *         models?: array<int|string, mixed>|null,
         *         current_model_id?: mixed,
         *     }>|null,
         *     linked_project_ids?: list<int|string>|null,
         * } $validated
         */
        $validated = $this->validated();

        $agents = collect($validated['agents'] ?? [])
            ->map(function (array $agent): array {
                $entry = [
                    'name' => $agent['name'],
                    'version' => trim($agent['version']),
                ];

                if (array_key_exists('capabilities', $agent) && is_array($agent['capabilities'])) {
                    $entry['capabilities'] = array_values(array_unique($agent['capabilities']));
                }

                if (array_key_exists('auth_status', $agent) && is_string($agent['auth_status'])) {
                    $entry['auth_status'] = $agent['auth_status'];
                }

                if (array_key_exists('models', $agent) && is_array($agent['models'])) {
                    $entry['has_models'] = true;
                    $entry['models'] = AgentModelCatalog::sanitizeModels(
                        $agent['models'],
                        CompanionHeartbeatData::MAX_MODELS_PER_AGENT,
                        CompanionHeartbeatData::MAX_MODEL_ID_LENGTH,
                        CompanionHeartbeatData::MAX_MODEL_NAME_LENGTH,
                    );
                }

                if (array_key_exists('current_model_id', $agent)) {
                    $entry['has_current_model_id'] = true;
                    $rawCurrentId = $agent['current_model_id'];
                    $trimmedCurrentId = is_string($rawCurrentId) ? trim($rawCurrentId) : '';
                    $entry['current_model_id'] = (
                        $trimmedCurrentId !== ''
                        && ! str_contains($trimmedCurrentId, "\0")
                        && mb_strlen($trimmedCurrentId) <= CompanionHeartbeatData::MAX_MODEL_ID_LENGTH
                    )
                        ? $trimmedCurrentId
                        : null;
                }

                if (array_key_exists('efforts', $agent) && is_array($agent['efforts'])) {
                    $entry['has_efforts'] = true;
                    $entry['efforts'] = AgentModelCatalog::sanitizeModels(
                        $agent['efforts'],
                        CompanionHeartbeatData::MAX_MODELS_PER_AGENT,
                        CompanionHeartbeatData::MAX_MODEL_ID_LENGTH,
                        CompanionHeartbeatData::MAX_MODEL_NAME_LENGTH,
                    );
                }

                if (array_key_exists('current_effort_id', $agent)) {
                    $entry['has_current_effort_id'] = true;
                    $rawCurrentEffortId = $agent['current_effort_id'];
                    $trimmedCurrentEffortId = is_string($rawCurrentEffortId) ? trim($rawCurrentEffortId) : '';
                    $entry['current_effort_id'] = (
                        $trimmedCurrentEffortId !== ''
                        && ! str_contains($trimmedCurrentEffortId, "\0")
                        && mb_strlen($trimmedCurrentEffortId) <= CompanionHeartbeatData::MAX_MODEL_ID_LENGTH
                    )
                        ? $trimmedCurrentEffortId
                        : null;
                }

                return $entry;
            })
            ->values()
            ->all();

        $linkedProjectIds = null;

        if (is_array($validated['linked_project_ids'] ?? null)) {
            $linkedProjectIds = collect($validated['linked_project_ids'])
                ->map(static fn (int|string $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return new CompanionHeartbeatData(
            companionVersion: trim($validated['companion_version']),
            agents: $agents,
            linkedProjectIds: $linkedProjectIds,
        );
    }
}
