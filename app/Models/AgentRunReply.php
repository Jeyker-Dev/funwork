<?php

namespace App\Models;

use Database\Factories\AgentRunReplyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'agent_run_id',
    'user_id',
    'body',
    'mode_id',
    'delivered_at',
])]
class AgentRunReply extends Model
{
    /** @use HasFactory<AgentRunReplyFactory> */
    use HasFactory;

    public const int MAX_BODY_LENGTH = 10_000;

    public const int MAX_MODE_ID_LENGTH = 64;

    public const string MODE_BUILD = 'build';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime',
        ];
    }

    public function agentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toCompanionReplyArray(): array
    {
        return [
            'id' => $this->id,
            'body' => $this->body,
            'mode_id' => $this->mode_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
