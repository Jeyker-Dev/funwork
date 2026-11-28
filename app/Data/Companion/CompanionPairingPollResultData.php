<?php

namespace App\Data\Companion;

use App\Enums\CompanionPairingStatus;
use App\Models\CompanionDevice;

readonly class CompanionPairingPollResultData
{
    public function __construct(
        public CompanionPairingStatus $status,
        public ?CompanionDevice $device = null,
        public ?string $plainTextToken = null,
    ) {}

    public static function pending(): self
    {
        return new self(CompanionPairingStatus::Pending);
    }

    public static function denied(): self
    {
        return new self(CompanionPairingStatus::Denied);
    }

    public static function expired(): self
    {
        return new self(CompanionPairingStatus::Expired);
    }

    public static function approved(CompanionDevice $device, string $plainTextToken): self
    {
        return new self(
            status: CompanionPairingStatus::Approved,
            device: $device,
            plainTextToken: $plainTextToken,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponseArray(): array
    {
        if ($this->status === CompanionPairingStatus::Approved && $this->device !== null && $this->plainTextToken !== null) {
            return [
                'status' => CompanionPairingStatus::Approved->value,
                'token' => $this->plainTextToken,
                'device' => [
                    'id' => $this->device->id,
                    'name' => $this->device->name,
                ],
            ];
        }

        return [
            'status' => $this->status->value,
        ];
    }
}
