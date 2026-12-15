<?php

namespace App\Actions\RunBriefs\Support;

use App\Actions\AiConversations\BuildAiChatMessagesAction;
use App\Data\AiProviders\AiChatMessage;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Task;
use App\Models\TaskStep;
use Illuminate\Support\Collection;

class RunBriefPromptBuilder
{
    public function __construct(
        private readonly BuildAiChatMessagesAction $buildChatMessages,
    ) {}

    /**
     * @return list<AiChatMessage>
     */
    public function build(AiConversation $conversation, Task $task, int $historyCap): array
    {
        ['context' => $context, 'truncated' => $isContextTruncated] = $this->buildChatMessages->projectContext($conversation);

        $systemMessage = new AiChatMessage(
            role: AiMessageRole::System,
            content: $this->buildSystemContent($task, $context, $isContextTruncated),
        );

        $historyMessages = $this->cappedHistoryMessages($conversation, $historyCap);

        $instructionMessage = new AiChatMessage(
            role: AiMessageRole::User,
            content: implode("\n", [
                'Draft an execution brief for this task based on the decisions made across the conversation above.',
                'Reference the task acceptance criteria and confirmed steps without rewriting them as the source of truth.',
                'Respond ONLY with a JSON object of the form {"content": "<markdown brief>", "sources": [<message_id>, ...]}.',
                'Include in "sources" only the integer IDs from [Message #ID] tags that directly support decisions in the brief.',
            ]),
        );

        return [
            $systemMessage,
            ...$historyMessages,
            $instructionMessage,
        ];
    }

    /**
     * @return array{content: string, sources: list<int>}
     */
    public function parseResponse(string $rawText): array
    {
        $trimmed = trim($rawText);
        $decoded = $this->decodeJsonPayload($trimmed);

        if (is_array($decoded) && is_string($decoded['content'] ?? null)) {
            $sources = [];

            if (is_array($decoded['sources'] ?? null)) {
                foreach ($decoded['sources'] as $sourceId) {
                    if (is_int($sourceId) && $sourceId > 0) {
                        $sources[] = $sourceId;
                    } elseif (is_string($sourceId) && ctype_digit($sourceId) && (int) $sourceId > 0) {
                        $sources[] = (int) $sourceId;
                    }
                }
            }

            return [
                'content' => trim($decoded['content']),
                'sources' => array_values(array_unique($sources)),
            ];
        }

        preg_match_all('/Message\s+#(\d+)/i', $trimmed, $matches);
        $extractedSources = array_values(array_unique(array_filter(
            array_map(static fn (string $id): int => (int) $id, $matches[1]),
            static fn (int $id): bool => $id > 0,
        )));

        return [
            'content' => $trimmed,
            'sources' => $extractedSources,
        ];
    }

    /**
     * @return list<AiChatMessage>
     */
    private function cappedHistoryMessages(AiConversation $conversation, int $historyCap): array
    {
        /** @var Collection<int, AiMessage> $messages */
        $messages = $conversation->messages()
            ->where('status', AiMessageStatus::Completed->value)
            ->reorder('id', 'desc')
            ->get();

        $selected = [];
        $usedChars = 0;

        foreach ($messages as $message) {
            $length = mb_strlen($message->content);

            if ($usedChars + $length > $historyCap) {
                break;
            }

            $usedChars += $length;
            array_unshift($selected, new AiChatMessage(
                role: $message->role,
                content: "[Message #{$message->id}] {$message->content}",
            ));
        }

        return $selected;
    }

    private function buildSystemContent(Task $task, string $context, bool $isContextTruncated): string
    {
        $criteria = trim((string) $task->description);
        $steps = $task->steps()->get(['title', 'position', 'status']);

        $stepLines = $steps->isEmpty()
            ? ['(none)']
            : $steps->map(static fn (TaskStep $step): string => sprintf(
                '%d. [%s] %s',
                $step->position + 1,
                $step->status->value,
                $step->title,
            ))->all();

        $lines = [
            'You are Keystone\'s run brief synthesizer.',
            'Summarize the engineering decisions from the conversation into a clear, actionable execution brief.',
            'Cite supporting conversation messages by their numeric [Message #ID] identifier.',
        ];

        if ($isContextTruncated) {
            $lines[] = 'Note: Project context is partial because it exceeded the size limit.';
        }

        $lines[] = '';
        $lines[] = "## Task #{$task->id}: {$task->title}";
        $lines[] = '';
        $lines[] = '### Acceptance Criteria';
        $lines[] = $criteria !== '' ? $criteria : '(none)';
        $lines[] = '';
        $lines[] = '### Task Steps';
        $lines[] = implode("\n", $stepLines);
        $lines[] = '';
        $lines[] = '## Project Context';
        $lines[] = '';
        $lines[] = $context;

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonPayload(string $text): ?array
    {
        $candidate = $text;

        if (preg_match('/^```(?:json)?\s*\R(.*?)\R```$/s', $text, $matches) === 1) {
            $candidate = trim($matches[1]);
        }

        if (! str_starts_with($candidate, '{')) {
            return null;
        }

        $decoded = json_decode($candidate, true);

        return is_array($decoded) ? $decoded : null;
    }
}
