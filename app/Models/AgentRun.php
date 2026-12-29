<?php

namespace App\Models;

use App\Actions\Companion\Support\AgentRunCriteriaBlock;
use App\Actions\Companion\Support\AgentRunPlanBlock;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Support\DateHelper;
use App\Support\TaskCriteria;
use Database\Factories\AgentRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'companion_device_id',
    'project_id',
    'task_id',
    'agent',
    'status',
    'branch_name',
    'acp_session_title',
    'plan_extras',
    'plan_warning',
    'criteria_coverage',
    'brief',
    'stop_reason',
    'usage',
    'diff_stat',
    'diff',
    'failure_reason',
    'started_at',
    'waiting_since',
    'finished_at',
    'cancel_requested_at',
])]
class AgentRun extends Model
{
    /** @use HasFactory<AgentRunFactory> */
    use HasFactory;

    public const string BRANCH_PREFIX = 'keystone/run-';

    public const int MAX_DIFF_BYTES = 262144;

    public const int MAX_STOP_REASON_LENGTH = 64;

    public const int MAX_FAILURE_REASON_LENGTH = 1000;

    public const int MAX_SESSION_TITLE_LENGTH = 255;

    public const int MAX_PLAN_WARNING_LENGTH = 255;

    public const int MAX_CRITERIA = 100;

    public const int MAX_EVIDENCE_PER_CRITERION = 10;

    public const int MAX_EVIDENCE_LENGTH = 300;

    public const string OFFLINE_FAILURE_REASON = 'Companion device went offline.';

    public const string WAITING_TIMEOUT_STOP_REASON = 'waiting_timeout';

    public const string USER_FINISHED_STOP_REASON = 'user_finished';

    public const string WAITING_TIMEOUT_FAILURE_REASON = 'Waiting for a reply timed out.';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agent' => AgentKind::class,
            'status' => AgentRunStatus::class,
            'plan_extras' => 'array',
            'criteria_coverage' => 'array',
            'brief' => 'array',
            'usage' => 'array',
            'diff_stat' => 'array',
            'started_at' => 'datetime',
            'waiting_since' => 'datetime',
            'finished_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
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

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AgentRunEvent::class)->orderBy('sequence');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(AgentRunPermission::class)->orderBy('id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(AgentRunReply::class)->orderBy('id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', AgentRunStatus::activeValues());
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    public function isCancelRequested(): bool
    {
        return $this->cancel_requested_at !== null;
    }

    public function durationSeconds(): ?int
    {
        if ($this->started_at === null || $this->finished_at === null) {
            return null;
        }

        return max(0, (int) $this->started_at->diffInSeconds($this->finished_at, absolute: false));
    }

    public function formattedDuration(): ?string
    {
        $seconds = $this->durationSeconds();

        return $seconds !== null ? DateHelper::formatDuration($seconds) : null;
    }

    public function formattedElapsedDuration(): ?string
    {
        if ($this->started_at === null) {
            return null;
        }

        $seconds = max(0, (int) $this->started_at->diffInSeconds(now(), absolute: false));

        return DateHelper::formatDuration($seconds);
    }

    public function formattedPrompt(): string
    {
        $prompt = $this->basePrompt();

        if (! $this->agent->supportsAcpPlan()) {
            $stepTitles = $this->planStepTitles();

            if ($stepTitles !== []) {
                $prompt = app(AgentRunPlanBlock::class)->appendToPrompt($prompt, $stepTitles);
            }
        }

        return app(AgentRunCriteriaBlock::class)->appendToPrompt(
            $prompt,
            TaskCriteria::fromMarkdown($this->task?->description),
        );
    }

    private function basePrompt(): string
    {
        $briefContent = is_array($this->brief) ? trim((string) ($this->brief['content'] ?? '')) : '';

        if ($briefContent !== '') {
            return $briefContent;
        }

        $title = trim((string) $this->task?->title);
        $description = trim((string) $this->task?->description);

        if ($description === '') {
            return $title;
        }

        return "{$title}\n\n{$description}";
    }

    /**
     * @return list<string>
     */
    private function planStepTitles(): array
    {
        if (! $this->task instanceof Task) {
            return [];
        }

        $steps = $this->task->relationLoaded('steps')
            ? $this->task->steps
            : $this->task->steps()->get(['id', 'title', 'position']);

        return $steps
            ->pluck('title')
            ->filter(static fn (mixed $title): bool => is_string($title) && trim($title) !== '')
            ->map(static fn (string $title): string => trim($title))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function toCompanionRunArray(): array
    {
        return [
            'id' => $this->id,
            'agent' => $this->agent->value,
            'status' => $this->status->value,
            'project_id' => $this->project_id,
            'branch_name' => $this->branch_name,
            'prompt' => $this->formattedPrompt(),
            'task' => [
                'id' => $this->task_id,
                'title' => (string) $this->task?->title,
                'description' => (string) ($this->task?->description ?? ''),
            ],
        ];
    }
}
