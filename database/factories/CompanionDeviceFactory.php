<?php

namespace Database\Factories;

use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanionDevice>
 */
class CompanionDeviceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plainTextToken = CompanionDevice::generatePlainTextToken();

        return [
            'user_id' => User::factory(),
            'name' => fake()->words(2, true),
            'platform' => fake()->randomElement(['darwin', 'linux', 'windows']),
            'companion_version' => '0.1.0',
            'agents' => null,
            'token_hash' => CompanionDevice::hashToken($plainTextToken),
            'last_seen_at' => null,
            'revoked_at' => null,
        ];
    }

    public function withPlainTextToken(string $plainTextToken): static
    {
        return $this->state(fn (array $attributes): array => [
            'token_hash' => CompanionDevice::hashToken($plainTextToken),
        ]);
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes): array => [
            'revoked_at' => now(),
        ]);
    }
}
