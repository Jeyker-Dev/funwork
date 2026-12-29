<?php

namespace Database\Factories;

use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentRun>
 */
class AgentRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'companion_device_id' => CompanionDevice::factory(),
            'project_id' => Project::factory(),
            'task_id' => Task::factory(),
            'agent' => AgentKind::Antigravity,
            'status' => AgentRunStatus::Pending,
            'branch_name' => 'keystone/run-'.fake()->unique()->numberBetween(1, 99999),
            'acp_session_title' => null,
            'plan_extras' => null,
            'plan_warning' => null,
            'criteria_coverage' => null,
            'stop_reason' => null,
            'usage' => null,
            'diff_stat' => null,
            'diff' => null,
            'failure_reason' => null,
            'started_at' => null,
            'waiting_since' => null,
            'finished_at' => null,
            'cancel_requested_at' => null,
        ];
    }

    public function running(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AgentRunStatus::Running,
            'started_at' => now(),
        ]);
    }

    public function awaitingApproval(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AgentRunStatus::AwaitingApproval,
            'started_at' => now(),
        ]);
    }

    public function waitingForUser(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AgentRunStatus::WaitingForUser,
            'started_at' => now()->subMinute(),
            'waiting_since' => now(),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => AgentRunStatus::Completed,
            'stop_reason' => 'end_turn',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }
}
