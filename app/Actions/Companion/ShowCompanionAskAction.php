<?php

namespace App\Actions\Companion;

use App\Actions\AiConversations\BuildAiChatMessagesAction;
use App\Data\AiProviders\AiChatMessage;
use App\Enums\AiMessageRole;
use App\Exceptions\Companion\AskMessageNotFoundException;
use App\Models\AiMessage;
use App\Models\CompanionDevice;

class ShowCompanionAskAction
{
    public function __construct(
        private readonly FindDeviceAskMessageAction $findDeviceAskMessage,
        private readonly BuildAiChatMessagesAction $buildMessages,
    ) {}

    /**
     * @return array{
     *     id: int,
     *     ai_conversation_id: int,
     *     project_id: int,
     *     status: string,
     *     project_context: string,
     *     history: list<array{role: string, content: string}>,
     *     question: string,
     *     previous_assistant_message_id: int|null,
     *     task_id: int|null,
     *     plan_steps: list<string>,
     * }
     */
    public function __invoke(CompanionDevice $device, int $messageId): array
    {
        $assistantMessage = $this->findDeviceAskMessage->find($device, $messageId);
        $conversation = $assistantMessage->conversation;

        $currentUserMessage = $conversation->messages()
            ->where('role', AiMessageRole::User->value)
            ->where('id', '<', $assistantMessage->id)
            ->reorder('id', 'desc')
            ->first();

        if (! $currentUserMessage instanceof AiMessage) {
            throw AskMessageNotFoundException::make();
        }

        $previousAssistantMessageId = $conversation->messages()
            ->where('role', AiMessageRole::Assistant->value)
            ->where('id', '<', $currentUserMessage->id)
            ->reorder('id', 'desc')
            ->value('id');

        ['context' => $projectContext] = $this->buildMessages->projectContext($conversation);
        $history = array_map(
            static fn (AiChatMessage $chatMessage): array => [
                'role' => $chatMessage->role->value,
                'content' => $chatMessage->content,
            ],
            $this->buildMessages->historyMessages($conversation, $currentUserMessage),
        );

        $task = $conversation->task;

        return [
            'id' => $assistantMessage->id,
            'ai_conversation_id' => $conversation->id,
            'project_id' => $conversation->project_id,
            'status' => $assistantMessage->status->value,
            'project_context' => $projectContext,
            'history' => $history,
            'question' => $currentUserMessage->content,
            'previous_assistant_message_id' => $previousAssistantMessageId,
            'task_id' => $task?->id,
            'plan_steps' => $task === null
                ? []
                : $task->steps->pluck('title')->values()->all(),
        ];
    }
}
