<?php

namespace Database\Factories;

use App\Enums\CompanionPairingStatus;
use App\Models\CompanionPairing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanionPairing>
 */
class CompanionPairingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plainDeviceCode = CompanionPairing::generateDeviceCode();

        return [
            'user_code' => CompanionPairing::generateUserCode(),
            'device_code_hash' => CompanionPairing::hashDeviceCode($plainDeviceCode),
            'device_name' => fake()->words(2, true),
            'platform' => fake()->randomElement(['darwin', 'linux', 'windows']),
            'companion_version' => '0.1.0',
            'status' => CompanionPairingStatus::Pending,
            'user_id' => null,
            'companion_device_id' => null,
            'expires_at' => now()->addMinutes(CompanionPairing::TTL_MINUTES),
        ];
    }

    public function withPlainDeviceCode(string $plainDeviceCode): static
    {
        return $this->state(fn (array $attributes): array => [
            'device_code_hash' => CompanionPairing::hashDeviceCode($plainDeviceCode),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes): array => [
            'expires_at' => now()->subMinute(),
        ]);
    }
}
