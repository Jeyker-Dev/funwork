<?php

namespace App\Actions\Companion;

use App\Enums\AgentPermissionStatus;
use App\Models\AiMessagePermission;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class FetchAskDecisionsAction
{
    public function __construct(
        private readonly FindDeviceAskMessageAction $findDeviceAskMessage,
    ) {}

    /**
     * @return array{cancel_requested: bool, decisions: list<array<string, mixed>>}
     */
    public function __invoke(CompanionDevice $device, int $messageId): array
    {
        return DB::transaction(function () use ($device, $messageId): array {
            $message = $this->findDeviceAskMessage->findForUpdate($device, $messageId);

            AiMessagePermission::query()
                ->where('ai_message_id', $message->id)
                ->expiredPending()
                ->update([
                    'status' => AgentPermissionStatus::Expired,
                ]);

            $decisions = AiMessagePermission::query()
                ->where('ai_message_id', $message->id)
                ->where('status', '!=', AgentPermissionStatus::Pending)
                ->whereNull('delivered_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($decisions->isNotEmpty()) {
                AiMessagePermission::query()
                    ->whereIn('id', $decisions->pluck('id'))
                    ->whereNull('delivered_at')
                    ->update([
                        'delivered_at' => now(),
                    ]);
            }

            return [
                'cancel_requested' => $message->status->isCancelled(),
                'decisions' => $decisions
                    ->map(static fn (AiMessagePermission $permission): array => $permission->toCompanionDecisionArray())
                    ->values()
                    ->all(),
            ];
        });
    }
}
