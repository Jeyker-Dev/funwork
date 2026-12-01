<?php

namespace App\Models;

use App\Enums\AgentPermissionStatus;
use Database\Factories\AgentRunPermissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'agent_run_id',
    'acp_request_id',
    'title',
    'kind',
    'options',
    'status',
    'chosen_option_id',
    'decided_by',
    'decided_at',
    'delivered_at',
    'expires_at',
])]
class AgentRunPermission extends Model
{
    /** @use HasFactory<AgentRunPermissionFactory> */
    use HasFactory;

    public const int DECISION_TIMEOUT_SECONDS = 300;

    public const int MAX_TITLE_LENGTH = 500;

    public const int MAX_KIND_LENGTH = 64;

    public const int MAX_OPTIONS_COUNT = 10;

    public const int MAX_ACP_REQUEST_ID_LENGTH = 128;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'status' => AgentPermissionStatus::class,
            'decided_at' => 'datetime',
            'delivered_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function agentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class);
    }

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActivePending(Builder $query): Builder
    {
        return $query
            ->where('status', AgentPermissionStatus::Pending)
            ->where('expires_at', '>', now());
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExpiredPending(Builder $query): Builder
    {
        return $query
            ->where('status', AgentPermissionStatus::Pending)
            ->where('expires_at', '<=', now());
    }

    public function isPending(): bool
    {
        return $this->status === AgentPermissionStatus::Pending;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->lte(now());
    }

    /**
     * @return array<string, mixed>
     */
    public function toCompanionDecisionArray(): array
    {
        return [
            'id' => $this->id,
            'acp_request_id' => $this->acp_request_id,
            'status' => $this->status->value,
            'chosen_option_id' => $this->chosen_option_id,
            'decided_at' => $this->decided_at?->toIso8601String(),
        ];
    }
}
