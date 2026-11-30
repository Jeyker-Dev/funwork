<?php

namespace Database\Factories;

use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentRunEvent>
 */
class AgentRunEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_run_id' => AgentRun::factory(),
            'sequence' => 1,
            'type' => 'message',
            'payload' => ['text' => fake()->sentence()],
            'created_at' => now(),
        ];
    }
}
