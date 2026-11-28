<?php

namespace App\Models;

use App\Enums\CompanionPairingStatus;
use Database\Factories\CompanionPairingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_code',
    'device_code_hash',
    'device_name',
    'platform',
    'companion_version',
    'status',
    'user_id',
    'companion_device_id',
    'expires_at',
])]
#[Hidden(['device_code_hash'])]
class CompanionPairing extends Model
{
    /** @use HasFactory<CompanionPairingFactory> */
    use HasFactory;

    public const int CODE_LENGTH = 8;

    public const int TTL_MINUTES = 10;

    public const int POLL_INTERVAL_SECONDS = 5;

    public const int DEVICE_CODE_BYTES = 32;

    /**
     * Unambiguous uppercase alphanumeric alphabet (excludes 0, O, 1, I, L).
     */
    public const string CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CompanionPairingStatus::class,
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function companionDevice(): BelongsTo
    {
        return $this->belongsTo(CompanionDevice::class);
    }

    public static function generateUserCode(): string
    {
        $maxIndex = strlen(self::CODE_ALPHABET) - 1;
        $code = '';

        for ($index = 0; $index < self::CODE_LENGTH; $index++) {
            $code .= self::CODE_ALPHABET[random_int(0, $maxIndex)];
        }

        return $code;
    }

    public static function normalizeUserCode(string $rawCode): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', trim($rawCode)));
    }

    public static function generateDeviceCode(): string
    {
        return bin2hex(random_bytes(self::DEVICE_CODE_BYTES));
    }

    public static function hashDeviceCode(string $plainDeviceCode): string
    {
        return hash('sha256', $plainDeviceCode);
    }

    public function platformLabel(): string
    {
        return CompanionDevice::formatPlatform($this->platform);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === CompanionPairingStatus::Pending;
    }

    public function markExpired(): void
    {
        $this->update([
            'status' => CompanionPairingStatus::Expired,
        ]);
    }

    public function approveFor(User $user): void
    {
        $this->update([
            'status' => CompanionPairingStatus::Approved,
            'user_id' => $user->id,
        ]);
    }

    public function denyFor(User $user): void
    {
        $this->update([
            'status' => CompanionPairingStatus::Denied,
            'user_id' => $user->id,
        ]);
    }

    public function markConsumedBy(CompanionDevice $device): void
    {
        $this->update([
            'status' => CompanionPairingStatus::Consumed,
            'companion_device_id' => $device->id,
        ]);
    }
}
