<?php

namespace App\Models;

use App\Enums\CompanionAgentCli;
use Database\Factories\CompanionDeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable([
    'user_id',
    'name',
    'platform',
    'companion_version',
    'agents',
    'linked_project_ids',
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

    public const int HEARTBEAT_INTERVAL_SECONDS = 15;

    public const int ONLINE_WINDOW_SECONDS = 45;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agents' => 'array',
            'linked_project_ids' => 'array',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(CompanionJob::class);
    }

    public function agentRuns(): HasMany
    {
        return $this->hasMany(AgentRun::class);
    }

    public function aiConversations(): HasMany
    {
        return $this->hasMany(AiConversation::class, 'companion_device_id');
    }

    public function askMessages(): HasMany
    {
        return $this->hasMany(AiMessage::class, 'companion_device_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOnline(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '>=', now()->subSeconds(self::ONLINE_WINDOW_SECONDS));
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

    public static function formatPlatform(string $platform): string
    {
        return match (strtolower(trim($platform))) {
            'darwin', 'macos' => 'macOS',
            'linux' => 'Linux',
            'windows', 'win32' => 'Windows',
            default => $platform,
        };
    }

    public function platformLabel(): string
    {
        return self::formatPlatform($this->platform);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isOnline(): bool
    {
        if ($this->isRevoked() || $this->last_seen_at === null) {
            return false;
        }

        return $this->last_seen_at->gte(now()->subSeconds(self::ONLINE_WINDOW_SECONDS));
    }

    public function hasLinkedProject(Project $project): bool
    {
        $linkedIds = array_map('intval', $this->linked_project_ids ?? []);

        return in_array($project->id, $linkedIds, true);
    }

    public function hasDetectedAgent(CompanionAgentCli $cli): bool
    {
        return $this->detectedAgentVersion($cli) !== null;
    }

    public function detectedAgentVersion(CompanionAgentCli $cli): ?string
    {
        foreach ($this->agents ?? [] as $agent) {
            if (is_array($agent) && ($agent['name'] ?? null) === $cli->value) {
                $version = trim((string) ($agent['version'] ?? ''));

                return $version !== '' ? $version : '';
            }
        }

        return null;
    }

    /**
     * @return Collection<int, self>
     */
    public static function readyForProjectAndAgent(User $user, Project $project, CompanionAgentCli $cli): Collection
    {
        return self::query()
            ->where('user_id', $user->id)
            ->online()
            ->latest('last_seen_at')
            ->latest('id')
            ->get(['id', 'user_id', 'name', 'platform', 'companion_version', 'agents', 'linked_project_ids', 'last_seen_at', 'revoked_at'])
            ->filter(static fn (self $device): bool => $device->hasLinkedProject($project) && $device->hasDetectedAgent($cli))
            ->values();
    }

    /**
     * @param  list<array{name: string, version: string}>  $agents
     * @param  list<int>|null  $linkedProjectIds
     */
    public function recordHeartbeat(string $companionVersion, array $agents, ?array $linkedProjectIds = null): void
    {
        $attributes = [
            'companion_version' => $companionVersion,
            'agents' => $agents,
            'last_seen_at' => now(),
        ];

        if ($linkedProjectIds !== null) {
            $attributes['linked_project_ids'] = array_values($linkedProjectIds);
        }

        $this->update($attributes);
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
