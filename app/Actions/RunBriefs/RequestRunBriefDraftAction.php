<?php

namespace App\Actions\RunBriefs;

use App\Actions\AiConversations\Support\ConversationReplyQueue;
use App\Enums\RunBriefStatus;
use App\Exceptions\RunBriefs\ConversationMissingTaskException;
use App\Models\AiConversation;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RequestRunBriefDraftAction
{
    public const int BRIEF_MAX_HISTORY_CHARS = 12_000;

    public function __construct(
        private readonly ConversationReplyQueue $replyQueue,
    ) {}

    public function __invoke(AiConversation $conversation, User $user): RunBrief
    {
        Gate::forUser($user)->authorize('update', $conversation);

        $draft = DB::transaction(function () use ($conversation): RunBrief {
            $lockedConversation = AiConversation::query()
                ->with(['project', 'task'])
                ->lockForUpdate()
                ->findOrFail($conversation->id);

            $task = $lockedConversation->task;

            if (! $task instanceof Task || $task->project_id !== $lockedConversation->project_id) {
                throw ConversationMissingTaskException::make();
            }

            // Enforce at most one current draft per conversation while preserving confirmed versions.
            $lockedConversation->runBriefs()
                ->whereIn('status', [RunBriefStatus::Draft->value, RunBriefStatus::Failed->value])
                ->delete();

            return RunBrief::create([
                'ai_conversation_id' => $lockedConversation->id,
                'task_id' => $task->id,
                'content' => '',
                'sources' => null,
                'status' => RunBriefStatus::Draft,
                'error' => null,
            ]);
        });

        $this->replyQueue->dispatchRunBriefDraft(
            $draft,
            $conversation,
            $draft->task,
            self::BRIEF_MAX_HISTORY_CHARS,
        );

        return $draft;
    }
}
