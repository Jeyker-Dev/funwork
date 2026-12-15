<?php

namespace Database\Factories;

use App\Enums\RunBriefStatus;
use App\Models\AiConversation;
use App\Models\RunBrief;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RunBrief>
 */
class RunBriefFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_conversation_id' => AiConversation::factory(),
            'task_id' => Task::factory(),
            'content' => fake()->paragraph(),
            'sources' => null,
            'status' => RunBriefStatus::Draft,
            'error' => null,
            'confirmed_at' => null,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => RunBriefStatus::Draft,
            'error' => null,
            'confirmed_at' => null,
        ]);
    }

    public function confirmed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => RunBriefStatus::Confirmed,
            'error' => null,
            'confirmed_at' => now(),
        ]);
    }

    public function failed(string $error = 'Something went wrong. Try again.'): static
    {
        return $this->state(fn (array $attributes): array => [
            'content' => '',
            'status' => RunBriefStatus::Failed,
            'error' => $error,
            'confirmed_at' => null,
        ]);
    }
}
