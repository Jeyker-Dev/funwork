<?php

namespace Database\Factories;

use App\Enums\AgentPermissionStatus;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiMessagePermission>
 */
class AiMessagePermissionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_message_id' => AiMessage::factory()->pending(),
            'acp_request_id' => 'tc-'.fake()->unique()->numerify('######'),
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
            'expires_at' => now()->addSeconds(AiMessagePermission::DECISION_TIMEOUT_SECONDS),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subSecond(),
        ]);
    }
}
