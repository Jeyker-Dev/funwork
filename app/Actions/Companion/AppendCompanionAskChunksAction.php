<?php

namespace App\Actions\Companion;

use App\Events\AskChunksAppended;
use App\Exceptions\Companion\AskChunkPayloadTooLargeException;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Exceptions\Companion\InvalidAskChunkSequenceException;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Support\AiReplyFormatter;
use Illuminate\Support\Facades\DB;

class AppendCompanionAskChunksAction
{
    public function __construct(
        private readonly FindDeviceAskMessageAction $findDeviceAskMessage,
    ) {}

    /**
     * @param  list<array{sequence: int, text: string}>  $chunks
     * @return array{appended: int, last_sequence: int, message_status: string, cancel_requested: bool}
     */
    public function __invoke(CompanionDevice $device, int $messageId, array $chunks): array
    {
        $requestBytes = 0;

        foreach ($chunks as $chunk) {
            $requestBytes += strlen($chunk['text']);
        }

        if ($requestBytes > AiMessage::MAX_CHUNK_REQUEST_BYTES) {
            throw AskChunkPayloadTooLargeException::requestTooLarge();
        }

        return DB::transaction(function () use ($device, $messageId, $chunks): array {
            $message = $this->findDeviceAskMessage->findForUpdate($device, $messageId);

            if ($message->status->isCancelled()) {
                return [
                    'appended' => 0,
                    'last_sequence' => (int) $message->last_chunk_sequence,
                    'message_status' => $message->status->value,
                    'cancel_requested' => true,
                ];
            }

            if (! $message->status->isPending()) {
                throw AskMessageAlreadyFinishedException::make();
            }

            $lastSequence = (int) $message->last_chunk_sequence;
            $appendedText = '';

            foreach ($chunks as $chunk) {
                $sequence = $chunk['sequence'];

                if ($sequence <= $lastSequence) {
                    throw InvalidAskChunkSequenceException::make();
                }

                $lastSequence = $sequence;
                $appendedText .= $chunk['text'];
            }

            $updatedContent = AiReplyFormatter::stripLocalFileLinks($message->content.$appendedText);

            if (strlen($updatedContent) > AiMessage::MAX_CONTENT_BYTES) {
                throw AskChunkPayloadTooLargeException::messageTooLarge();
            }

            $message->update([
                'content' => $updatedContent,
                'last_chunk_sequence' => $lastSequence,
            ]);

            $conversationId = (int) $message->ai_conversation_id;

            DB::afterCommit(static function () use ($conversationId, $messageId, $chunks): void {
                foreach ($chunks as $chunk) {
                    AskChunksAppended::dispatch(
                        $conversationId,
                        $messageId,
                        $chunk['sequence'],
                        $chunk['text'],
                    );
                }
            });

            return [
                'appended' => count($chunks),
                'last_sequence' => $lastSequence,
                'message_status' => $message->status->value,
                'cancel_requested' => false,
            ];
        });
    }
}
