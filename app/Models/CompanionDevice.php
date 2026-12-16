<?php

namespace App\Models;

use App\Enums\AgentAuthStatus;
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
    'agent_models',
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

    public const string ASK_CAPABILITY = 'ask';

    /**
     * Companions released before T2 omit the `capabilities` key; Antigravity still counts as ask-capable when omitted (S3).
     *
     * @var list<string>
     */
    public const array LEGACY_ASK_CAPABLE_WITHOUT_CAPABILITIES = [
        CompanionAgentCli::Antigravity->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agents' => 'array',
            'agent_models' => 'array',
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

    public function hasAskCapability(CompanionAgentCli $cli): bool
    {
        $entry = $this->findAgentEntry($cli);

        if ($entry === null) {
            return false;
        }

        if (! array_key_exists('capabilities', $entry)) {
            return in_array($cli->value, self::LEGACY_ASK_CAPABLE_WITHOUT_CAPABILITIES, true);
        }

        return is_array($entry['capabilities'])
            && in_array(self::ASK_CAPABILITY, $entry['capabilities'], true);
    }

    public function detectedAgentVersion(CompanionAgentCli $cli): ?string
    {
        $agent = $this->findAgentEntry($cli);

        if ($agent === null) {
            return null;
        }

        $version = trim((string) ($agent['version'] ?? ''));

        return $version !== '' ? $version : '';
    }

    public function agentAuthStatus(CompanionAgentCli $cli): ?AgentAuthStatus
    {
        $agent = $this->findAgentEntry($cli);

        if ($agent === null || ! is_string($agent['auth_status'] ?? null)) {
            return null;
        }

        return AgentAuthStatus::tryFrom($agent['auth_status']);
    }

    public function isAgentSignedOut(CompanionAgentCli $cli): bool
    {
        return $this->agentAuthStatus($cli) === AgentAuthStatus::SignedOut;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAgentEntry(CompanionAgentCli $cli): ?array
    {
        foreach ($this->agents ?? [] as $agent) {
            if (is_array($agent) && ($agent['name'] ?? null) === $cli->value) {
                return $agent;
            }
        }

        return null;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function agentModels(CompanionAgentCli $cli): array
    {
        $entry = ($this->agent_models ?? [])[$cli->value] ?? null;

        if (! is_array($entry) || ! is_array($entry['models'] ?? null)) {
            return [];
        }

        return array_values(array_filter(
            $entry['models'],
            static fn (mixed $model): bool => is_array($model)
                && is_string($model['id'] ?? null)
                && is_string($model['name'] ?? null),
        ));
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function agentEfforts(CompanionAgentCli $cli): array
    {
        $entry = ($this->agent_models ?? [])[$cli->value] ?? null;

        if (! is_array($entry) || ! is_array($entry['efforts'] ?? null)) {
            return [];
        }

        return array_values(array_filter(
            $entry['efforts'],
            static fn (mixed $effort): bool => is_array($effort)
                && is_string($effort['id'] ?? null)
                && is_string($effort['name'] ?? null),
        ));
    }

    public function hasAgentEffort(CompanionAgentCli $cli, string $effortId): bool
    {
        return collect($this->agentEfforts($cli))->contains(
            static fn (array $effort): bool => $effort['id'] === $effortId,
        );
    }

    public function defaultAgentEffortId(CompanionAgentCli $cli): ?string
    {
        $entry = ($this->agent_models ?? [])[$cli->value] ?? null;

        if (! is_array($entry) || ! is_string($entry['current_effort_id'] ?? null)) {
            return null;
        }

        $currentId = trim($entry['current_effort_id']);

        return $currentId !== '' ? $currentId : null;
    }

    public function defaultAgentModelId(CompanionAgentCli $cli): ?string
    {
        $entry = ($this->agent_models ?? [])[$cli->value] ?? null;

        if (! is_array($entry) || ! is_string($entry['current_model_id'] ?? null)) {
            return null;
        }

        $currentId = trim($entry['current_model_id']);

        return $currentId !== '' ? $currentId : null;
    }

    /**
     * @return array{id: string, name: string}|null
     */
    public function findAgentModel(CompanionAgentCli $cli, string $modelId): ?array
    {
        foreach ($this->agentModels($cli) as $model) {
            if ($model['id'] === $modelId) {
                return $model;
            }
        }

        return null;
    }

    public function hasAgentModel(CompanionAgentCli $cli, string $modelId): bool
    {
        return $this->findAgentModel($cli, $modelId) !== null;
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
            ->get(['id', 'user_id', 'name', 'platform', 'companion_version', 'agents', 'agent_models', 'linked_project_ids', 'last_seen_at', 'revoked_at'])
            ->filter(static fn (self $device): bool => $device->hasLinkedProject($project) && $device->hasDetectedAgent($cli))
            ->values();
    }

    /**
     * @param  list<array{
     *     name: string,
     *     version: string,
     *     models?: list<array{id: string, name: string}>|null,
     *     has_models?: bool,
     *     current_model_id?: ?string,
     *     has_current_model_id?: bool,
     * }>  $agents
     * @param  list<int>|null  $linkedProjectIds
     */
    public function recordHeartbeat(string $companionVersion, array $agents, ?array $linkedProjectIds = null): void
    {
        $storedAgents = [];
        $mergedAgentModels = $this->agent_models ?? [];
        $hasModelUpdates = false;

        foreach ($agents as $agent) {
            $agentName = $agent['name'];
            $storedAgent = [
                'name' => $agentName,
                'version' => $agent['version'],
            ];

            if (array_key_exists('capabilities', $agent)) {
                $storedAgent['capabilities'] = $agent['capabilities'];
            }

            if (array_key_exists('auth_status', $agent) && is_string($agent['auth_status'])) {
                $storedAgent['auth_status'] = $agent['auth_status'];
            }

            $storedAgents[] = $storedAgent;

            $hasModels = (bool) ($agent['has_models'] ?? array_key_exists('models', $agent));
            $hasCurrentModelId = (bool) ($agent['has_current_model_id'] ?? array_key_exists('current_model_id', $agent));
            $hasEfforts = (bool) ($agent['has_efforts'] ?? array_key_exists('efforts', $agent));
            $hasCurrentEffortId = (bool) ($agent['has_current_effort_id'] ?? array_key_exists('current_effort_id', $agent));

            if (! $hasModels && ! $hasCurrentModelId && ! $hasEfforts && ! $hasCurrentEffortId) {
                continue;
            }

            $hasModelUpdates = true;
            $existingEntry = is_array($mergedAgentModels[$agentName] ?? null) ? $mergedAgentModels[$agentName] : [];
            $existingModels = is_array($existingEntry['models'] ?? null) ? $existingEntry['models'] : [];

            $nextModels = $hasModels && is_array($agent['models'] ?? null)
                ? $agent['models']
                : $existingModels;

            $candidateCurrentId = $hasCurrentModelId
                ? ($agent['current_model_id'] ?? null)
                : ($existingEntry['current_model_id'] ?? null);

            $validModelIds = array_column($nextModels, 'id');
            $nextCurrentId = is_string($candidateCurrentId) && in_array($candidateCurrentId, $validModelIds, true)
                ? $candidateCurrentId
                : null;

            $existingEfforts = is_array($existingEntry['efforts'] ?? null) ? $existingEntry['efforts'] : [];
            $nextEfforts = $hasEfforts && is_array($agent['efforts'] ?? null)
                ? $agent['efforts']
                : $existingEfforts;

            $candidateEffortId = $hasCurrentEffortId
                ? ($agent['current_effort_id'] ?? null)
                : ($existingEntry['current_effort_id'] ?? null);

            $validEffortIds = array_column($nextEfforts, 'id');
            $nextCurrentEffortId = is_string($candidateEffortId) && in_array($candidateEffortId, $validEffortIds, true)
                ? $candidateEffortId
                : null;

            $mergedAgentModels[$agentName] = [
                'current_model_id' => $nextCurrentId,
                'models' => array_values($nextModels),
                'current_effort_id' => $nextCurrentEffortId,
                'efforts' => array_values($nextEfforts),
            ];
        }

        $attributes = [
            'companion_version' => $companionVersion,
            'agents' => $storedAgents,
            'last_seen_at' => now(),
        ];

        if ($hasModelUpdates) {
            $attributes['agent_models'] = $mergedAgentModels;
        }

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
