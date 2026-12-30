<?php

namespace App\Models;

use App\Concerns\CompanionPermissionBehavior;
use Database\Factories\AiMessagePermissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'ai_message_id',
    'acp_request_id',
    'title',
    'kind',
    'folder',
    'blocked_path',
    'options',
    'status',
    'chosen_option_id',
    'decided_by',
    'decided_at',
    'delivered_at',
    'expires_at',
])]
class AiMessagePermission extends Model
{
    use CompanionPermissionBehavior;

    /** @use HasFactory<AiMessagePermissionFactory> */
    use HasFactory;

    public const int DECISION_TIMEOUT_SECONDS = AgentRunPermission::DECISION_TIMEOUT_SECONDS;

    public const int MAX_FOLDER_LENGTH = 1024;

    public function aiMessage(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }

    public function isMcpRequest(): bool
    {
        return strtolower($this->kind) === 'mcp' || str_starts_with(strtolower(trim($this->title)), 'mcp');
    }
}
