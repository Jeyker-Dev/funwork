<?php

namespace Database\Factories;

use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentRunReply>
 */
class AgentRunReplyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_run_id' => AgentRun::factory()->waitingForUser(),
            'user_id' => User::factory(),
            'body' => fake()->sentence(),
            'delivered_at' => null,
        ];
    }

    public function delivered(): static
    {
        return $this->state(fn (array $attributes): array => [
            'delivered_at' => now(),
        ]);
    }
}
