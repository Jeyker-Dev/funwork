<?php

namespace Database\Factories;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(),
            'description' => fake()->paragraph(),
            'status' => fake()->randomElement(TaskStatus::cases()),
            'priority' => fake()->randomElement(TaskPriority::cases()),
            'due_date' => fake()->date(),
            'project_id' => Project::factory(),
            'position' => fake()->numberBetween(1, 10),
            'plan_confirmed_at' => now(),
        ];
    }

    public function planNotConfirmed(): static
    {
        return $this->state(fn (): array => [
            'plan_confirmed_at' => null,
        ]);
    }
}
