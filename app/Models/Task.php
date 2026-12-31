<?php

namespace App\Models;

use App\Enums\AgentRunStatus;
use App\Enums\PlanRiskCategory;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Observers\TaskObserver;
use App\Support\Markdown;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

#[Fillable([
    'title',
    'description',
    'project_id',
    'position',
    'status',
    'due_date',
    'priority',
    'area_id',
    'plan_confirmed_at',
    'plan_risk_category',
    'plan_risk_acknowledged_at',
])]
#[ObservedBy(TaskObserver::class)]
class Task extends Model
{
    use HasFactory;

    public const int DUE_SOON_DAYS = 3;

    protected static function booted(): void
    {
        static::saving(function (Task $task): void {
            if ((! $task->exists || $task->isDirty('status')) && ! $task->isDirty('status_changed_at')) {
                $task->status_changed_at = now();
            }

            if ($task->status !== TaskStatus::Done) {
                $task->completed_at = null;

                return;
            }

            if ((! $task->exists || $task->isDirty('status')) && ! $task->isDirty('completed_at')) {
                $task->completed_at = now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'due_date' => 'datetime',
            'completed_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'plan_confirmed_at' => 'datetime',
            'plan_risk_category' => PlanRiskCategory::class,
            'plan_risk_acknowledged_at' => 'datetime',
            'status' => TaskStatus::class,
            'priority' => TaskPriority::class,
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function projectName(): string
    {
        return $this->project->name;
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function agentRuns(): HasMany
    {
        return $this->hasMany(AgentRun::class)->latest('id');
    }

    public function latestAgentRun(): HasOne
    {
        return $this->hasOne(AgentRun::class)->latestOfMany();
    }

    public function isReadyToReview(): bool
    {
        return $this->status === TaskStatus::Doing
            && $this->latestAgentRun?->status === AgentRunStatus::Completed;
    }

    public function aiConversations(): HasMany
    {
        return $this->hasMany(AiConversation::class, 'task_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(TaskStep::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Alias required by route scopeBindings() on /projects/{project}/tasks/{task}/runs/{run}.
     */
    public function runs(): HasMany
    {
        return $this->agentRuns();
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', '!=', TaskStatus::Done->value);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function scopeOverdue(Builder $query, string $localToday): Builder
    {
        return $query->open()->whereDate('due_date', '<', $localToday);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function scopeDueToday(Builder $query, string $localToday): Builder
    {
        return $query->open()->whereDate('due_date', $localToday);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function scopeUrgent(Builder $query, string $localToday): Builder
    {
        return $query->open()->whereDate('due_date', '<=', $localToday);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function scopeDueSoon(Builder $query, string $localToday, int $days = self::DUE_SOON_DAYS): Builder
    {
        $upcomingEnd = Carbon::parse($localToday)->addDays($days)->toDateString();

        return $query->open()
            ->whereDate('due_date', '>', $localToday)
            ->whereDate('due_date', '<=', $upcomingEnd);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    public function scopeDueThisWeek(Builder $query, string $localToday): Builder
    {
        $anchor = CarbonImmutable::parse($localToday);
        $weekStart = $anchor->startOfWeek()->toDateString();
        $weekEnd = $anchor->endOfWeek()->toDateString();

        return $query->open()
            ->whereDate('due_date', '>=', $weekStart)
            ->whereDate('due_date', '<=', $weekEnd);
    }

    public const int MAX_DESCRIPTION_LENGTH = 65535;

    private const int EXCERPT_LENGTH = 200;

    public function changeStatus(TaskStatus $status): void
    {
        $this->update([
            'status' => $status,
        ]);
    }

    public function updateDescription(string $description): void
    {
        $this->update([
            'description' => $description,
        ]);
    }

    public function updateTitle(string $title): void
    {
        $this->update([
            'title' => $title,
        ]);
    }

    public function acknowledgePlanRisk(PlanRiskCategory $category): void
    {
        $this->update([
            'plan_risk_category' => $category,
            'plan_risk_acknowledged_at' => now(),
        ]);
    }

    public function hasPlanRiskAcknowledgement(PlanRiskCategory $category): bool
    {
        return $this->plan_risk_acknowledged_at !== null
            && $this->plan_risk_category === $category;
    }

    public function confirmPlan(PlanRiskCategory $category = PlanRiskCategory::None): void
    {
        $this->update([
            'plan_confirmed_at' => now(),
            'plan_risk_category' => $category,
        ]);
    }

    public function invalidatePlanConfirmation(): void
    {
        if ($this->plan_confirmed_at === null && $this->plan_risk_acknowledged_at === null) {
            return;
        }

        $this->update([
            'plan_confirmed_at' => null,
            'plan_risk_acknowledged_at' => null,
        ]);
    }

    public function hasConfirmedPlan(): bool
    {
        return $this->plan_confirmed_at !== null;
    }

    protected function descriptionHtml(): Attribute
    {
        return Attribute::make(
            get: fn (): HtmlString => Markdown::toHtml($this->description)
        )->shouldCache();
    }

    protected function descriptionExcerpt(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if (blank($this->description)) {
                    return '';
                }

                $html = (string) $this->description_html;
                $decoded = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return Str::limit(Str::squish($decoded), self::EXCERPT_LENGTH);
            }
        )->shouldCache();
    }
}
