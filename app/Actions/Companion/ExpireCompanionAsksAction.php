<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\AiMessage;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ExpireCompanionAsksAction
{
    public function __construct(
        private readonly ExpireRunBriefDraftJobsAction $expireRunBriefDraftJobs,
    ) {}

    /**
     * @return array{expired_permissions: int, failed_offline_asks: int, failed_timed_out_asks: int}
     */
    public function __invoke(): array
    {
        $now = now();
        $onlineCutoff = $now->copy()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS);
        $timeoutCutoff = $now->copy()->subMinutes(AiMessage::COMPANION_TIMEOUT_MINUTES);

        return DB::transaction(function () use ($now, $onlineCutoff, $timeoutCutoff): array {
            $expiredPermissions = AiMessagePermission::query()
                ->expiredPending()
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $offlineIds = AiMessage::query()
                ->where('role', AiMessageRole::Assistant->value)
                ->where('status', AiMessageStatus::Pending->value)
                ->where(static function ($query): void {
                    $query->whereNotNull('companion_device_id')
                        ->orWhereNotNull('device_label');
                })
                ->where(static function ($query) use ($onlineCutoff): void {
                    $query->whereNull('companion_device_id')
                        ->orWhereHas('companionDevice', static function ($deviceQuery) use ($onlineCutoff): void {
                            $deviceQuery->whereNotNull('revoked_at')
                                ->orWhere(static function ($offlineQuery) use ($onlineCutoff): void {
                                    $offlineQuery->whereNull('last_seen_at')
                                        ->orWhere('last_seen_at', '<', $onlineCutoff);
                                });
                        });
                })
                ->pluck('id');

            $failedOffline = 0;

            if ($offlineIds->isNotEmpty()) {
                $failedOffline = AiMessage::query()
                    ->whereIn('id', $offlineIds)
                    ->where('status', AiMessageStatus::Pending->value)
                    ->update([
                        'status' => AiMessageStatus::Failed->value,
                        'error' => AiMessage::OFFLINE_FAILURE_REASON,
                    ]);

                $this->expirePermissionsForMessages($offlineIds->all());
                $this->failAskJobsForMessages($offlineIds->all(), AiMessage::OFFLINE_FAILURE_REASON, $now);
            }

            $timedOutIds = AiMessage::query()
                ->where('role', AiMessageRole::Assistant->value)
                ->where('status', AiMessageStatus::Pending->value)
                ->where(static function ($query): void {
                    $query->whereNotNull('companion_device_id')
                        ->orWhereNotNull('device_label');
                })
                ->where('updated_at', '<=', $timeoutCutoff)
                ->pluck('id');

            $failedTimedOut = 0;

            if ($timedOutIds->isNotEmpty()) {
                $failedTimedOut = AiMessage::query()
                    ->whereIn('id', $timedOutIds)
                    ->where('status', AiMessageStatus::Pending->value)
                    ->update([
                        'status' => AiMessageStatus::Failed->value,
                        'error' => AiMessage::TIMEOUT_FAILURE_REASON,
                    ]);

                $this->expirePermissionsForMessages($timedOutIds->all());
                $this->failAskJobsForMessages($timedOutIds->all(), AiMessage::TIMEOUT_FAILURE_REASON, $now);
            }

            $this->expireRunBriefDraftJobs->__invoke(
                $now,
                $now->copy()->subMinutes(ExpireRunBriefDraftJobsAction::CLAIMED_TIMEOUT_MINUTES),
            );

            return [
                'expired_permissions' => $expiredPermissions,
                'failed_offline_asks' => $failedOffline,
                'failed_timed_out_asks' => $failedTimedOut,
            ];
        });
    }

    /**
     * @param  list<int>  $messageIds
     */
    private function expirePermissionsForMessages(array $messageIds): void
    {
        if ($messageIds === []) {
            return;
        }

        AiMessagePermission::query()
            ->whereIn('ai_message_id', $messageIds)
            ->where('status', AgentPermissionStatus::Pending)
            ->update([
                'status' => AgentPermissionStatus::Expired,
            ]);
    }

    /**
     * @param  list<int>  $messageIds
     */
    private function failAskJobsForMessages(array $messageIds, string $reason, CarbonInterface $now): void
    {
        if ($messageIds === []) {
            return;
        }

        CompanionJob::query()
            ->where('type', CompanionJobType::AskAgent)
            ->whereIn('status', [CompanionJobStatus::Pending, CompanionJobStatus::Claimed])
            ->where(static function ($query) use ($messageIds): void {
                foreach ($messageIds as $messageId) {
                    $query->orWhere('payload->ai_message_id', $messageId);
                }
            })
            ->update([
                'status' => CompanionJobStatus::Failed,
                'result' => json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
                'completed_at' => $now,
            ]);
    }
}
