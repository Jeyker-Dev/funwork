<?php

namespace App\Models;

use Database\Factories\CompanionDeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable([
    'user_id',
    'name',
    'platform',
    'companion_version',
    'agents',
    'token_hash',
    'last_seen_at',
    'revoked_at',
])]
#[Hidden(['token_hash'])]
class CompanionDevice extends Model
{
    /** @use HasFactory<CompanionDeviceFactory> */
    use HasFactory;

    public const string TOKEN_PREFIX = 'kc_';

    public const int TOKEN_RANDOM_LENGTH = 40;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agents' => 'array',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function generatePlainTextToken(): string
    {
        return self::TOKEN_PREFIX.Str::random(self::TOKEN_RANDOM_LENGTH);
    }

    public static function hasValidTokenPrefix(string $plainTextToken): bool
    {
        return str_starts_with($plainTextToken, self::TOKEN_PREFIX);
    }

    public static function hashToken(string $plainTextToken): string
    {
        return hash('sha256', $plainTextToken);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function revoke(): void
    {
        if ($this->isRevoked()) {
            return;
        }

        $this->update([
            'revoked_at' => now(),
        ]);
    }
}
