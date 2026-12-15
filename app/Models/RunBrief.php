<?php

namespace App\Models;

use App\Enums\RunBriefStatus;
use Database\Factories\RunBriefFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'ai_conversation_id',
    'task_id',
    'content',
    'sources',
    'status',
    'error',
    'confirmed_at',
])]
class RunBrief extends Model
{
    /** @use HasFactory<RunBriefFactory> */
    use HasFactory;

    public const string GENERATION_FAILURE_MESSAGE = 'Something went wrong. Try again.';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'content' => '',
        'status' => RunBriefStatus::Draft->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sources' => 'array',
            'status' => RunBriefStatus::class,
            'confirmed_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function isPendingGeneration(): bool
    {
        return $this->status === RunBriefStatus::Draft && trim((string) $this->content) === '';
    }

    public function markFailedIfDraft(string $error): bool
    {
        $affected = self::query()
            ->whereKey($this->id)
            ->where('status', RunBriefStatus::Draft->value)
            ->update([
                'status' => RunBriefStatus::Failed->value,
                'error' => $error,
                'updated_at' => now(),
            ]);

        if ($affected === 1) {
            $this->refresh();

            return true;
        }

        return false;
    }
}
