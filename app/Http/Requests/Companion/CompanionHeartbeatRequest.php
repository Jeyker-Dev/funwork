<?php

namespace App\Http\Requests\Companion;

use App\Data\Companion\CompanionHeartbeatData;
use App\Enums\CompanionAgentCli;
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
            'agents.*.name' => ['required', 'string', 'distinct', Rule::enum(CompanionAgentCli::class)],
            'agents.*.version' => ['required', 'string', 'max:'.CompanionHeartbeatData::MAX_AGENT_VERSION_LENGTH],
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
            'agents.*.name.enum' => 'Unsupported agent CLI name.',
            'agents.*.name.distinct' => 'Duplicate agent CLI entries are not allowed.',
            'agents.*.version.required' => 'Each detected agent CLI must include a version.',
        ];
    }

    public function toDto(): CompanionHeartbeatData
    {
        /** @var array{companion_version: string, agents?: list<array{name: string, version: string}>|null} $validated */
        $validated = $this->validated();

        $agents = collect($validated['agents'] ?? [])
            ->map(static fn (array $agent): array => [
                'name' => $agent['name'],
                'version' => trim($agent['version']),
            ])
            ->values()
            ->all();

        return new CompanionHeartbeatData(
            companionVersion: trim($validated['companion_version']),
            agents: $agents,
        );
    }
}
