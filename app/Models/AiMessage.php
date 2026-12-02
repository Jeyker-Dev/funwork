<?php

namespace App\Models;

use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use Database\Factories\AiMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'ai_conversation_id',
    'companion_device_id',
    'role',
    'content',
    'model',
    'device_label',
    'files_read',
    'usage',
    'last_chunk_sequence',
    'pickup_ms',
    'setup_ms',
    'answer_ms',
    'status',
    'error',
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

    public const int MAX_FILE_PATH_LENGTH = 500;

    public const int MAX_FAILURE_REASON_LENGTH = 1_000;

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
            'usage' => 'array',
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

    public function isFromCompanion(): bool
    {
        return filled($this->device_label) || $this->companion_device_id !== null;
    }

    public function hasTimings(): bool
    {
        return $this->pickup_ms !== null || $this->setup_ms !== null || $this->answer_ms !== null;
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

    public function markFailed(string $error): void
    {
        $this->update([
            'status' => AiMessageStatus::Failed,
            'error' => $error,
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
            'usage' => null,
            'last_chunk_sequence' => 0,
            'pickup_ms' => null,
            'setup_ms' => null,
            'answer_ms' => null,
            'status' => AiMessageStatus::Pending,
            'error' => null,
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
            'usage' => null,
            'last_chunk_sequence' => 0,
            'pickup_ms' => null,
            'setup_ms' => null,
            'answer_ms' => null,
            'status' => AiMessageStatus::Pending,
            'error' => null,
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
