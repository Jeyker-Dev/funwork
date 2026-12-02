<?php

namespace App\Actions\Companion;

use App\Data\Companion\FinishCompanionAskData;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\AskMessageAlreadyFinishedException;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Support\AiReplyFormatter;
use Illuminate\Support\Facades\DB;

class FinishCompanionAskAction
{
    private const string DEFAULT_FAILURE_REASON = 'The local agent failed to answer. Try again.';

    public function __construct(
        private readonly FindDeviceAskMessageAction $findDeviceAskMessage,
    ) {}

    public function __invoke(CompanionDevice $device, int $messageId, FinishCompanionAskData $input): AiMessage
    {
        return DB::transaction(function () use ($device, $messageId, $input): AiMessage {
            $message = $this->findDeviceAskMessage->findForUpdate($device, $messageId);

            if (! $message->status->isPending()) {
                throw AskMessageAlreadyFinishedException::make();
            }

            $sanitizedFiles = $input->filesRead !== null
                ? AiMessage::sanitizeReadFiles($input->filesRead)
                : [];
            $storedFiles = $sanitizedFiles !== [] ? $sanitizedFiles : null;
            $sanitizedContent = AiReplyFormatter::stripLocalFileLinks($message->content);

            if ($input->status === AiMessageStatus::Completed) {
                $message->update([
                    'content' => $sanitizedContent,
                    'model' => $input->modelUsed ?? AiMessage::ANTIGRAVITY_MODEL_LABEL,
                    'files_read' => $storedFiles,
                    'usage' => $input->usage,
                    'pickup_ms' => $input->pickupMs,
                    'setup_ms' => $input->setupMs,
                    'answer_ms' => $input->answerMs,
                    'status' => AiMessageStatus::Completed,
                    'error' => null,
                ]);
            } else {
                $reason = $input->failureReason ?? self::DEFAULT_FAILURE_REASON;

                $message->update([
                    'content' => $sanitizedContent,
                    'model' => $input->modelUsed ?? $message->model,
                    'files_read' => $storedFiles,
                    'usage' => $input->usage,
                    'pickup_ms' => $input->pickupMs,
                    'setup_ms' => $input->setupMs,
                    'answer_ms' => $input->answerMs,
                    'status' => AiMessageStatus::Failed,
                    'error' => $reason,
                ]);
            }

            $message->conversation->touch();

            $this->finalizeAskJobs($device, $message, $input->status, $input->failureReason);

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
