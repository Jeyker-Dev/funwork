<?php

namespace App\Concerns;

use App\Enums\AgentPermissionStatus;
use App\Exceptions\Companion\InvalidAgentPermissionOptionException;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait CompanionPermissionBehavior
{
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

    public function resolveDecisionStatus(string $optionId): AgentPermissionStatus
    {
        $matchedOption = collect($this->options)
            ->first(static fn (mixed $option): bool => is_array($option) && ($option['optionId'] ?? null) === $optionId);

        if (! is_array($matchedOption)) {
            throw InvalidAgentPermissionOptionException::make();
        }

        $kind = strtolower((string) ($matchedOption['kind'] ?? ''));

        if (str_starts_with($kind, 'reject') || strtolower($optionId) === 'deny') {
            return AgentPermissionStatus::Denied;
        }

        return AgentPermissionStatus::Allowed;
    }

    public function allowOptionId(): ?string
    {
        return $this->findOptionIdByKinds(['allow_once', 'allow_always'], 'allow');
    }

    public function rejectOptionId(): ?string
    {
        return $this->findOptionIdByKinds(['reject_once', 'reject_always'], 'reject');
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

    /**
     * @param  list<string>  $preferredKinds
     */
    private function findOptionIdByKinds(array $preferredKinds, string $prefixFallback): ?string
    {
        $options = is_array($this->options) ? $this->options : [];

        foreach ($preferredKinds as $preferredKind) {
            foreach ($options as $option) {
                if (
                    is_array($option)
                    && strtolower((string) ($option['kind'] ?? '')) === $preferredKind
                    && is_string($option['optionId'] ?? null)
                ) {
                    return $option['optionId'];
                }
            }
        }

        foreach ($options as $option) {
            if (
                is_array($option)
                && str_starts_with(strtolower((string) ($option['kind'] ?? '')), $prefixFallback)
                && is_string($option['optionId'] ?? null)
            ) {
                return $option['optionId'];
            }
        }

        return null;
    }
}
