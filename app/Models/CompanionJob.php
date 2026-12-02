<?php

namespace App\Models;

use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use Database\Factories\CompanionJobFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'companion_device_id',
    'user_id',
    'type',
    'payload',
    'status',
    'result',
    'claimed_at',
    'completed_at',
    'expires_at',
])]
class CompanionJob extends Model
{
    /** @use HasFactory<CompanionJobFactory> */
    use HasFactory;

    public const int PENDING_TTL_SECONDS = 120;

    public const int POLL_INTERVAL_SECONDS = 3;

    public const int MAX_PENDING_LISTED = 20;

    public const string RATE_LIMITER_NAME = 'companion-jobs';

    public const int MAX_POLL_ATTEMPTS_PER_MINUTE = 60;

    public const int MAX_RESULT_BYTES = 8192;

    public const int MAX_FAILURE_REASON_LENGTH = 500;

    public const int MAX_ERROR_CODE_LENGTH = 64;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CompanionJobType::class,
            'payload' => 'array',
            'status' => CompanionJobStatus::class,
            'result' => 'array',
            'claimed_at' => 'datetime',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function companionDevice(): BelongsTo
    {
        return $this->belongsTo(CompanionDevice::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePendingUnexpiredForDevice(Builder $query, CompanionDevice $device): Builder
    {
        return $query
            ->where('companion_device_id', $device->id)
            ->where('status', CompanionJobStatus::Pending)
            ->where('expires_at', '>', now());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExpiredPending(Builder $query): Builder
    {
        return $query
            ->where('status', CompanionJobStatus::Pending)
            ->where('expires_at', '<=', now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }

    public function isPending(): bool
    {
        return $this->status === CompanionJobStatus::Pending;
    }

    public function isClaimed(): bool
    {
        return $this->status === CompanionJobStatus::Claimed;
    }

    public function markExpired(): void
    {
        $this->update([
            'status' => CompanionJobStatus::Expired,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function markCompleted(array $result): void
    {
        $this->update([
            'status' => CompanionJobStatus::Completed,
            'result' => $result,
            'completed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function markFailed(array $result): void
    {
        $this->update([
            'status' => CompanionJobStatus::Failed,
            'result' => $result,
            'completed_at' => now(),
        ]);
    }

    /**
     * Single source of truth for serializing a job to companion API responses.
     *
     * @return array<string, mixed>
     */
    public function toCompanionArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'payload' => $this->payload,
            'status' => $this->status->value,
            'expires_at' => $this->expires_at->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
