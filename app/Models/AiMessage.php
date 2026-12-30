<?php

namespace App\Models;

use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use Database\Factories\AiMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'ai_conversation_id',
    'companion_device_id',
    'role',
    'content',
    'model',
    'device_label',
    'files_read',
    'tools_used',
    'usage',
    'last_chunk_sequence',
    'pickup_ms',
    'setup_ms',
    'answer_ms',
    'status',
    'error',
    'plan_warning',
    'plan_changes',
])]
class AiMessage extends Model
{
    /** @use HasFactory<AiMessageFactory> */
    use HasFactory;

    public const string ANTIGRAVITY_MODEL_LABEL = 'Antigravity';

    public const int MAX_CHUNK_BATCH_SIZE = 100;

    public const int MAX_CHUNK_REQUEST_BYTES = 32_768;

    public const int MAX_CONTENT_BYTES = 262_144;

    public const int MAX_FILES_READ = 50;

    public const int MAX_SKILLS_READ = 30;

    public const int MAX_MCP_CALLS = 50;

    public const int MAX_COMMAND_TOOLS = 50;

    public const int MAX_TOOL_NAME_LENGTH = 120;

    public const int MAX_COMMAND_TEXT_LENGTH = 500;

    /**
     * @var list<string>
     */
    public const array ALLOWED_TOOL_OUTCOMES = ['allowed', 'denied', 'failed'];

    public const int MAX_FILE_PATH_LENGTH = 500;

    public const int MAX_FAILURE_REASON_LENGTH = 1_000;

    public const int MAX_PLAN_WARNING_LENGTH = 255;

    public const int MAX_TIMING_MS = 86_400_000;

    public const int COMPANION_TIMEOUT_MINUTES = 5;

    public const string OFFLINE_FAILURE_REASON = 'Companion device went offline.';

    public const string TIMEOUT_FAILURE_REASON = 'The local agent timed out before finishing the reply.';

    protected function casts(): array
    {
        return [
            'role' => AiMessageRole::class,
            'status' => AiMessageStatus::class,
            'files_read' => 'array',
            'tools_used' => 'array',
            'usage' => 'array',
            'plan_changes' => 'array',
            'last_chunk_sequence' => 'integer',
            'pickup_ms' => 'integer',
            'setup_ms' => 'integer',
            'answer_ms' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function companionDevice(): BelongsTo
    {
        return $this->belongsTo(CompanionDevice::class, 'companion_device_id');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(AiMessagePermission::class, 'ai_message_id')->orderBy('id');
    }

    public function isFromCompanion(): bool
    {
        return filled($this->device_label) || $this->companion_device_id !== null;
    }

    public function hasTimings(): bool
    {
        return $this->pickup_ms !== null || $this->setup_ms !== null || $this->answer_ms !== null;
    }

    /**
     * @return array{
     *     files: list<string>,
     *     skills: list<string>,
     *     mcp_calls: list<array{server: string, tool: string, outcome: string}>,
     *     commands: list<array{text: string, outcome: string}>,
     * }
     */
    public function groupedToolsUsed(): array
    {
        $tools = is_array($this->tools_used) ? $this->tools_used : [];

        return [
            'files' => is_array($this->files_read) ? array_values($this->files_read) : [],
            'skills' => is_array($tools['skills'] ?? null) ? array_values($tools['skills']) : [],
            'mcp_calls' => is_array($tools['mcp_calls'] ?? null) ? array_values($tools['mcp_calls']) : [],
            'commands' => is_array($tools['commands'] ?? null) ? array_values($tools['commands']) : [],
        ];
    }

    public function hasNoToolAccess(): bool
    {
        return $this->role === AiMessageRole::Assistant
            && $this->conversation !== null
            && ! $this->conversation->usesCompanionDevice();
    }

    public function hasRichToolsUsed(): bool
    {
        $grouped = $this->groupedToolsUsed();

        return $grouped['skills'] !== []
            || $grouped['mcp_calls'] !== []
            || $grouped['commands'] !== [];
    }

    /**
     * @return list<array{
     *     step_id: int,
     *     action: string,
     *     title: string,
     *     previous_status: ?string,
     *     previous_completed_by_run_id: ?int,
     *     next_status: string,
     * }>
     */
    public function appliedPlanChanges(): array
    {
        $applied = is_array($this->plan_changes) ? ($this->plan_changes['applied'] ?? null) : null;

        return is_array($applied) ? array_values($applied) : [];
    }

    /**
     * @return list<array{
     *     step_id: int,
     *     title: string,
     *     current_status: string,
     *     completed_by_run_id: int,
     *     proposed_status: string,
     * }>
     */
    public function pendingPlanConfirmations(): array
    {
        $pending = is_array($this->plan_changes) ? ($this->plan_changes['pending_confirmation'] ?? null) : null;

        return is_array($pending) ? array_values($pending) : [];
    }

    public function hasPlanChanges(): bool
    {
        return $this->appliedPlanChanges() !== [] && ! $this->isPlanChangeUndone();
    }

    public function isPlanChangeUndone(): bool
    {
        return is_array($this->plan_changes) && filled($this->plan_changes['undone_at'] ?? null);
    }

    public function hasPendingPlanConfirmations(): bool
    {
        return $this->pendingPlanConfirmations() !== [];
    }

    public function markCompleted(string $content, string $model): void
    {
        $this->update([
            'content' => $content,
            'model' => $model,
            'status' => AiMessageStatus::Completed,
            'error' => null,
        ]);
    }

    public function markCompletedIfPending(string $content, string $model): bool
    {
        $affected = self::query()
            ->whereKey($this->id)
            ->where('status', AiMessageStatus::Pending->value)
            ->update([
                'content' => $content,
                'model' => $model,
                'status' => AiMessageStatus::Completed->value,
                'error' => null,
                'updated_at' => now(),
            ]);

        if ($affected === 1) {
            $this->refresh();

            return true;
        }

        return false;
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status' => AiMessageStatus::Failed,
            'error' => $error,
        ]);
    }

    public function markFailedIfPending(string $error): bool
    {
        $affected = self::query()
            ->whereKey($this->id)
            ->where('status', AiMessageStatus::Pending->value)
            ->update([
                'status' => AiMessageStatus::Failed->value,
                'error' => $error,
                'updated_at' => now(),
            ]);

        if ($affected === 1) {
            $this->refresh();

            return true;
        }

        return false;
    }

    public function markCancelled(): void
    {
        $this->update([
            'status' => AiMessageStatus::Cancelled,
            'error' => null,
        ]);
    }

    public function resetToPending(): void
    {
        $this->update([
            'companion_device_id' => null,
            'device_label' => null,
            'content' => '',
            'model' => null,
            'files_read' => null,
            'tools_used' => null,
            'usage' => null,
            'last_chunk_sequence' => 0,
            'pickup_ms' => null,
            'setup_ms' => null,
            'answer_ms' => null,
            'status' => AiMessageStatus::Pending,
            'error' => null,
            'plan_warning' => null,
            'plan_changes' => null,
        ]);
    }

    public function resetToPendingForDevice(CompanionDevice $device): void
    {
        $this->update([
            'companion_device_id' => $device->id,
            'device_label' => $device->name,
            'content' => '',
            'model' => null,
            'files_read' => null,
            'tools_used' => null,
            'usage' => null,
            'last_chunk_sequence' => 0,
            'pickup_ms' => null,
            'setup_ms' => null,
            'answer_ms' => null,
            'status' => AiMessageStatus::Pending,
            'error' => null,
            'plan_warning' => null,
            'plan_changes' => null,
        ]);
    }

    /**
     * Normalizes repository-relative paths and drops any absolute or outside-repo entries.
     *
     * @param  array<int, mixed>  $paths
     * @return list<string>
     */
    public static function sanitizeReadFiles(array $paths): array
    {
        $sanitized = [];

        foreach ($paths as $rawPath) {
            if (! is_string($rawPath)) {
                continue;
            }

            $normalized = self::normalizeRepoRelativePath($rawPath);

            if ($normalized === null || in_array($normalized, $sanitized, true)) {
                continue;
            }

            $sanitized[] = $normalized;

            if (count($sanitized) >= self::MAX_FILES_READ) {
                break;
            }
        }

        return $sanitized;
    }

    private static function normalizeRepoRelativePath(string $rawPath): ?string
    {
        $trimmed = trim($rawPath);

        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return null;
        }

        if (
            preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\//', $trimmed) === 1
            || preg_match('/^[a-zA-Z]:/', $trimmed) === 1
            || str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '\\\\')
            || str_starts_with($trimmed, '//')
            || $trimmed === '~'
            || str_starts_with($trimmed, '~/')
            || str_starts_with($trimmed, '~\\')
        ) {
            return null;
        }

        $forwardSlashed = str_replace('\\', '/', $trimmed);
        $segments = explode('/', $forwardSlashed);
        $stack = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($stack === []) {
                    return null;
                }

                array_pop($stack);

                continue;
            }

            $stack[] = $segment;
        }

        if ($stack === []) {
            return null;
        }

        $normalized = implode('/', $stack);

        if (mb_strlen($normalized) > self::MAX_FILE_PATH_LENGTH) {
            return null;
        }

        return $normalized;
    }
}
