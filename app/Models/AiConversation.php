<?php

namespace App\Models;

use App\Enums\AgentKind;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use Database\Factories\AiConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable([
    'user_id',
    'project_id',
    'task_id',
    'ai_connection_id',
    'companion_device_id',
    'companion_agent',
    'agent_model_id',
    'agent_effort_id',
    'title',
])]
class AiConversation extends Model
{
    /** @use HasFactory<AiConversationFactory> */
    use HasFactory;

    public const int TITLE_MAX_LENGTH = 80;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function aiConnection(): BelongsTo
    {
        return $this->belongsTo(AiConnection::class, 'ai_connection_id');
    }

    public function companionDevice(): BelongsTo
    {
        return $this->belongsTo(CompanionDevice::class, 'companion_device_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class, 'ai_conversation_id')->orderBy('id');
    }

    public function runBriefs(): HasMany
    {
        return $this->hasMany(RunBrief::class, 'ai_conversation_id')->orderBy('id');
    }

    public function usesCompanionDevice(): bool
    {
        return $this->companion_device_id !== null;
    }

    public function companionAgentKind(): AgentKind
    {
        return $this->companion_agent !== null
            ? (AgentKind::tryFrom($this->companion_agent) ?? AgentKind::Antigravity)
            : AgentKind::Antigravity;
    }

    public function selectAiConnection(AiConnection $connection): void
    {
        $this->update([
            'ai_connection_id' => $connection->id,
            'companion_device_id' => null,
            'companion_agent' => null,
            'agent_model_id' => null,
            'agent_effort_id' => null,
        ]);
    }

    public function selectCompanionDevice(CompanionDevice $device, AgentKind $agent = AgentKind::Antigravity): void
    {
        $storedAgent = $agent->storedConversationAgent();

        $attributes = [
            'companion_device_id' => $device->id,
            'companion_agent' => $storedAgent,
            'ai_connection_id' => null,
        ];

        if ($this->companion_device_id !== $device->id || $this->companion_agent !== $storedAgent) {
            $attributes['agent_model_id'] = null;
            $attributes['agent_effort_id'] = null;
        }

        $this->update($attributes);
    }

    public function selectAgentModel(?string $modelId): void
    {
        $this->update([
            'agent_model_id' => $modelId,
        ]);
    }

    public function selectAgentEffort(?string $effortId): void
    {
        $this->update([
            'agent_effort_id' => $effortId,
        ]);
    }

    /**
     * Resolves the effort ID to send in an Ask job, falling back to the device default for the CLI.
     */
    public function resolveCompanionEffortIdForSend(CompanionDevice $device): ?string
    {
        $agentKind = $this->companionAgentKind();

        if (! $agentKind->supportsAskEfforts()) {
            return null;
        }

        $cli = $agentKind->toCompanionAgentCli();

        if ($this->agent_effort_id !== null) {
            if ($device->hasAgentEffort($cli, $this->agent_effort_id)) {
                return $this->agent_effort_id;
            }

            $this->agent_effort_id = null;
        }

        return $device->defaultAgentEffortId($cli);
    }

    /**
     * Resolves the model ID to send in an Ask job, clearing stale choices back to the device default.
     */
    public function resolveCompanionModelIdForSend(CompanionDevice $device): ?string
    {
        $agentKind = $this->companionAgentKind();

        if (! $agentKind->supportsAskModels()) {
            $this->agent_model_id = null;

            return null;
        }

        $cli = $agentKind->toCompanionAgentCli();

        if ($this->agent_model_id !== null) {
            if ($device->hasAgentModel($cli, $this->agent_model_id)) {
                return $this->agent_model_id;
            }

            $this->agent_model_id = null;
        }

        return $device->defaultAgentModelId($cli);
    }

    public function hasPendingReply(): bool
    {
        return $this->messages()
            ->where('role', AiMessageRole::Assistant->value)
            ->where('status', AiMessageStatus::Pending->value)
            ->exists();
    }

    public function latestAssistantMessage(): ?AiMessage
    {
        /** @var AiMessage|null $message */
        $message = $this->messages()
            ->where('role', AiMessageRole::Assistant->value)
            ->reorder('id', 'desc')
            ->first();

        return $message;
    }

    /**
     * Resolves the conversation's AI connection, falling back to the user's current default.
     */
    public function preferredAiConnection(): ?AiConnection
    {
        if ($this->aiConnection instanceof AiConnection) {
            return $this->aiConnection;
        }

        /** @var AiConnection|null $default */
        $default = $this->user?->aiConnections()
            ->where('is_default', true)
            ->first()
            ?? $this->user?->aiConnections()->latest('id')->first();

        return $default;
    }

    public static function titleForTask(Task $task): string
    {
        $title = 'Task: '.self::collapseTitleWhitespace($task->title);

        if (mb_strlen($title) <= self::TITLE_MAX_LENGTH) {
            return $title;
        }

        return rtrim(mb_substr($title, 0, self::TITLE_MAX_LENGTH - 1)).'…';
    }

    public function generateTitleFromQuestion(string $question): string
    {
        return Str::limit(self::collapseTitleWhitespace($question), self::TITLE_MAX_LENGTH, '…');
    }

    private static function collapseTitleWhitespace(string $text): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($text));

        return is_string($collapsed) ? $collapsed : trim($text);
    }
}
