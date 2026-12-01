<?php

namespace Database\Factories;

use App\Enums\AgentPermissionStatus;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentRunPermission>
 */
class AgentRunPermissionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_run_id' => AgentRun::factory(),
            'acp_request_id' => 'req-'.fake()->unique()->numerify('######'),
            'title' => 'php artisan test --compact',
            'kind' => 'execute',
            'options' => [
                ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
                ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
            ],
            'status' => AgentPermissionStatus::Pending,
            'chosen_option_id' => null,
            'decided_by' => null,
            'decided_at' => null,
            'delivered_at' => null,
            'expires_at' => now()->addSeconds(AgentRunPermission::DECISION_TIMEOUT_SECONDS),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subSecond(),
        ]);
    }
}
