<?php

namespace App\Actions\Companion;

use App\Actions\AiConversations\ApplyAskPlanBlockAction;
use App\Data\Companion\FinishCompanionAskData;
use App\Enums\AgentPermissionStatus;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Events\AskMessageFinished;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Support\AiReplyFormatter;
use App\Support\AskToolsUsedSanitizer;
use Illuminate\Support\Facades\DB;

class FinishCompanionAskAction
{
    private const string DEFAULT_FAILURE_REASON = 'The local agent failed to answer. Try again.';

    public function __construct(
        private readonly FindDeviceAskMessageAction $findDeviceAskMessage,
        private readonly ApplyAskPlanBlockAction $applyAskPlanBlock,
    ) {}

    public function __invoke(CompanionDevice $device, int $messageId, FinishCompanionAskData $input): AiMessage
    {
        return DB::transaction(function () use ($device, $messageId, $input): AiMessage {
            $message = $this->findDeviceAskMessage->findForUpdate($device, $messageId);

            if ($message->status->isCancelled()) {
                if ($input->status !== AiMessageStatus::Cancelled) {
                    throw AskMessageAlreadyFinishedException::make();
                }

                $this->finalizeAskJobs($device, $message, AiMessageStatus::Cancelled, 'Cancelled by user.');

                return $message->refresh();
            }

            if (! $message->status->isPending()) {
                throw AskMessageAlreadyFinishedException::make();
            }

            $sanitizedTools = AskToolsUsedSanitizer::sanitize(
                $input->filesRead ?? [],
                $input->toolsUsed,
            );
            $storedFiles = $sanitizedTools['files_read'] !== [] ? $sanitizedTools['files_read'] : null;
            $storedToolsUsed = $sanitizedTools['tools_used'];
            $sanitizedContent = AiReplyFormatter::stripLocalFileLinks($message->content);

            $attributes = [
                'content' => $sanitizedContent,
                'files_read' => $storedFiles,
                'tools_used' => $storedToolsUsed,
                'usage' => $input->usage,
                'pickup_ms' => $input->pickupMs,
                'setup_ms' => $input->setupMs,
                'answer_ms' => $input->answerMs,
            ];

            if ($input->status === AiMessageStatus::Completed) {
                $attributes['model'] = $input->modelUsed ?? AiMessage::ANTIGRAVITY_MODEL_LABEL;
                $attributes['status'] = AiMessageStatus::Completed;
                $attributes['error'] = null;
            } elseif ($input->status === AiMessageStatus::Cancelled) {
                $attributes['model'] = $input->modelUsed ?? $message->model;
                $attributes['status'] = AiMessageStatus::Cancelled;
                $attributes['error'] = null;
            } else {
                $attributes['model'] = $input->modelUsed ?? $message->model;
                $attributes['status'] = AiMessageStatus::Failed;
                $attributes['error'] = $input->failureReason ?? self::DEFAULT_FAILURE_REASON;
            }

            $message->update($attributes);

            if ($attributes['status'] === AiMessageStatus::Completed) {
                ($this->applyAskPlanBlock)($message);
            }

            AiMessagePermission::query()
                ->where('ai_message_id', $message->id)
                ->where('status', AgentPermissionStatus::Pending)
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $message->conversation->touch();

            $this->finalizeAskJobs($device, $message, $input->status, $input->failureReason);

            $conversationId = (int) $message->ai_conversation_id;
            $finishedMessageId = (int) $message->id;
            $finalStatus = $attributes['status']->value;

            DB::afterCommit(static function () use ($conversationId, $finishedMessageId, $finalStatus): void {
                AskMessageFinished::dispatch(
                    $conversationId,
                    $finishedMessageId,
                    $finalStatus,
                );
            });

            return $message->refresh();
        });
    }

    private function finalizeAskJobs(
        CompanionDevice $device,
        AiMessage $message,
        AiMessageStatus $status,
        ?string $failureReason,
    ): void {
        $jobStatus = $status === AiMessageStatus::Completed
            ? CompanionJobStatus::Completed
            : CompanionJobStatus::Failed;

        $result = $status === AiMessageStatus::Completed
            ? ['ai_message_id' => $message->id]
            : ['ai_message_id' => $message->id, 'reason' => $failureReason ?? self::DEFAULT_FAILURE_REASON];

        CompanionJob::query()
            ->where('companion_device_id', $device->id)
            ->where('type', CompanionJobType::AskAgent)
            ->whereIn('status', [CompanionJobStatus::Pending, CompanionJobStatus::Claimed])
            ->where('payload->ai_message_id', $message->id)
            ->update([
                'status' => $jobStatus,
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'completed_at' => now(),
            ]);
    }
}
