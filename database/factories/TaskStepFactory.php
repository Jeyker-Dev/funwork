<?php

namespace Database\Factories;

use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\Task;
use App\Models\TaskStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskStep>
 */
class TaskStepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_id' => Task::factory(),
            'title' => fake()->sentence(4),
            'position' => 0,
            'status' => TaskStepStatus::Pending,
            'completed_by_run_id' => null,
        ];
    }

    public function running(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TaskStepStatus::Running,
            'completed_by_run_id' => null,
        ]);
    }

    public function done(?AgentRun $run = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TaskStepStatus::Done,
            'completed_by_run_id' => $run?->id,
        ]);
    }
}
