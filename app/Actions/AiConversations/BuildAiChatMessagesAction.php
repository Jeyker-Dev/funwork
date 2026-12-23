<?php

namespace App\Actions\AiConversations;

use App\Actions\Companion\Support\AgentRunPlanBlock;
use App\Actions\Projects\BuildProjectContextAction;
use App\Data\AiProviders\AiChatMessage;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Task;
use App\Models\TaskStep;
use Illuminate\Support\Collection;

/**
 * Assembles the ordered prompt payload (grounded instructions + live project
 * context, capped Completed history, and the current question) for an AI reply.
 */
class BuildAiChatMessagesAction
{
    public const int MAX_CONTEXT_CHARS = 24_000;

    public const int MAX_HISTORY_CHARS = 12_000;

    public function __construct(
        private readonly BuildProjectContextAction $buildProjectContext,
    ) {}

    /**
     * @return list<AiChatMessage>
     */
    public function __invoke(AiConversation $conversation, AiMessage $currentUserMessage): array
    {
        ['context' => $context, 'truncated' => $isContextTruncated] = $this->projectContext($conversation);

        $systemMessage = new AiChatMessage(
            role: AiMessageRole::System,
            content: $this->buildSystemContent($conversation, $context, $isContextTruncated),
        );

        $historyMessages = $this->historyMessages($conversation, $currentUserMessage);

        return [
            $systemMessage,
            ...$historyMessages,
            new AiChatMessage($currentUserMessage->role, $currentUserMessage->content),
        ];
    }

    /**
     * @return array{context: string, truncated: bool}
     */
    public function projectContext(AiConversation $conversation): array
    {
        $rawContext = ($this->buildProjectContext)($conversation->project, $conversation->user);
        $isContextTruncated = mb_strlen($rawContext) > self::MAX_CONTEXT_CHARS;

        return [
            'context' => $isContextTruncated
                ? mb_substr($rawContext, 0, self::MAX_CONTEXT_CHARS)
                : $rawContext,
            'truncated' => $isContextTruncated,
        ];
    }

    /**
     * Selects Completed messages prior to the current question within the history cap,
     * dropping oldest messages first.
     *
     * @return list<AiChatMessage>
     */
    public function historyMessages(AiConversation $conversation, AiMessage $currentUserMessage): array
    {
        /** @var Collection<int, AiMessage> $previous */
        $previous = $conversation->messages()
            ->where('id', '<', $currentUserMessage->id)
            ->where('status', AiMessageStatus::Completed->value)
            ->reorder('id', 'desc')
            ->get();

        $selected = [];
        $usedChars = 0;

        foreach ($previous as $message) {
            $length = mb_strlen($message->content);

            if ($usedChars + $length > self::MAX_HISTORY_CHARS) {
                break;
            }

            $usedChars += $length;
            array_unshift($selected, new AiChatMessage($message->role, $message->content));
        }

        return $selected;
    }

    private function buildSystemContent(AiConversation $conversation, string $context, bool $isContextTruncated): string
    {
        $instructions = [
            'You are Keystone\'s project assistant.',
            'Answer only from the project context provided below.',
            'Cite sources inline using ADR codes (for example ADR-001), task IDs (for example Task #12), or notebook page titles.',
            'If the answer is not in the project context, say so clearly instead of guessing.',
            'Refuse questions that are unrelated to this project.',
        ];

        if ($isContextTruncated) {
            $instructions[] = 'Note: The project context below is partial because it exceeded the size limit; mention this if relevant details might be missing.';
        }

        $task = $conversation->task;

        if ($task instanceof Task) {
            $instructions[] = $this->planBlockInstructions($task);
        }

        return implode("\n", $instructions)."\n\n## Project Context\n\n".$context;
    }

    private function planBlockInstructions(Task $task): string
    {
        $stepTitles = $task->steps
            ->map(static fn (TaskStep $step): string => '- '.$step->title)
            ->implode("\n");

        return implode("\n", [
            'This conversation is about a task. If a decision in this conversation changes the task plan, end your reply with a `'.AgentRunPlanBlock::FENCE_TAG.'` fenced JSON block that lists only the changed steps.',
            'Use an existing step title exactly as written below to update that step. Use a new title to add a step. Copy titles character for character; do not translate them.',
            'Allowed status values: `pending`, `in_progress`, `completed`. Do not write anything after the closing fence. If the plan did not change, do not include the block.',
            "Current plan steps:\n".($stepTitles !== '' ? $stepTitles : '(none)'),
            '```'.AgentRunPlanBlock::FENCE_TAG,
            '{',
            '  "steps": [',
            '    {"title": "Exact step title", "status": "completed"}',
            '  ]',
            '}',
            '```',
        ]);
    }
}
