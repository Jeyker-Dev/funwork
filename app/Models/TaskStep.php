<?php

namespace App\Models;

use App\Enums\TaskStepStatus;
use Database\Factories\TaskStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'task_id',
    'title',
    'position',
    'status',
    'completed_by_run_id',
])]
class TaskStep extends Model
{
    /** @use HasFactory<TaskStepFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'position' => 0,
        'status' => TaskStepStatus::Pending->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'status' => TaskStepStatus::class,
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function completedByRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'completed_by_run_id');
    }

    public function isCompletedByRun(): bool
    {
        return $this->status === TaskStepStatus::Done && $this->completed_by_run_id !== null;
    }
}
