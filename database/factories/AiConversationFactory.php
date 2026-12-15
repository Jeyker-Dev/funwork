<?php

namespace Database\Factories;

use App\Models\AiConversation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiConversation>
 */
class AiConversationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'project_id' => Project::factory(),
            'task_id' => null,
            'ai_connection_id' => null,
            'title' => null,
        ];
    }

    public function forTask(Task $task): static
    {
        return $this->state(fn (): array => [
            'project_id' => $task->project_id,
            'task_id' => $task->id,
        ]);
    }
}
