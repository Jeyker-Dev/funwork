<?php

namespace App\Actions\Companion;

use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class FetchAgentRunRepliesAction
{
    /**
     * @return array{cancel_requested: bool, replies: list<array<string, mixed>>}
     */
    public function __invoke(CompanionDevice $device, int $runId): array
    {
        return DB::transaction(function () use ($device, $runId): array {
            $run = AgentRun::query()
                ->whereKey($runId)
                ->where('companion_device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                throw AgentRunNotFoundException::make();
            }

            $replies = AgentRunReply::query()
                ->where('agent_run_id', $run->id)
                ->whereNull('delivered_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($replies->isNotEmpty()) {
                AgentRunReply::query()
                    ->whereIn('id', $replies->pluck('id'))
                    ->whereNull('delivered_at')
                    ->update([
                        'delivered_at' => now(),
                    ]);

                if ($run->status === AgentRunStatus::WaitingForUser) {
                    $run->update([
                        'status' => AgentRunStatus::Running,
                        'waiting_since' => null,
                    ]);
                }
            }

            return [
                'cancel_requested' => $run->isCancelRequested(),
                'replies' => $replies
                    ->map(static fn (AgentRunReply $reply): array => $reply->toCompanionReplyArray())
                    ->values()
                    ->all(),
            ];
        });
    }
}
