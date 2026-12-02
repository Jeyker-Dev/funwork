<?php

namespace App\Models;

use App\Concerns\CompanionPermissionBehavior;
use Database\Factories\AgentRunPermissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'agent_run_id',
    'acp_request_id',
    'title',
    'kind',
    'options',
    'status',
    'chosen_option_id',
    'decided_by',
    'decided_at',
    'delivered_at',
    'expires_at',
])]
class AgentRunPermission extends Model
{
    use CompanionPermissionBehavior;

    /** @use HasFactory<AgentRunPermissionFactory> */
    use HasFactory;

    public const int DECISION_TIMEOUT_SECONDS = 300;

    public const int MAX_TITLE_LENGTH = 500;

    public const int MAX_KIND_LENGTH = 64;

    public const int MAX_OPTIONS_COUNT = 10;

    public const int MAX_ACP_REQUEST_ID_LENGTH = 128;

    public function agentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class);
    }
}
