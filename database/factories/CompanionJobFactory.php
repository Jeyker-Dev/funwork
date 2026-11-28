<?php

namespace Database\Factories;

use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanionJob>
 */
class CompanionJobFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'companion_device_id' => CompanionDevice::factory(),
            'user_id' => User::factory(),
            'type' => CompanionJobType::Ping,
            'payload' => static fn (array $attributes): array => [
                'device_id' => $attributes['companion_device_id'],
            ],
            'status' => CompanionJobStatus::Pending,
            'result' => null,
            'claimed_at' => null,
            'completed_at' => null,
            'expires_at' => now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS),
        ];
    }

    public function claimed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => CompanionJobStatus::Claimed,
            'claimed_at' => now(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subSecond(),
        ]);
    }
}
