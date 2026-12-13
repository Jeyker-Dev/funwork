<?php

namespace App\Models;

use Database\Factories\AgentRunEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'agent_run_id',
    'sequence',
    'type',
    'payload',
    'created_at',
])]
class AgentRunEvent extends Model
{
    /** @use HasFactory<AgentRunEventFactory> */
    use HasFactory;

    public const int MAX_EVENT_PAYLOAD_BYTES = 32768;

    public const int MAX_BATCH_SIZE = 100;

    public const string TYPE_PLAN = 'plan';

    /**
     * @var list<string>
     */
    public const array ALLOWED_TYPES = [
        'message',
        'thought',
        'tool_call',
        'tool_call_update',
        'usage',
        'session_info',
        self::TYPE_PLAN,
    ];

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function agentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class);
    }
}
