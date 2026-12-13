<?php

namespace App\Actions\Companion;

use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\AgentRunEventPayloadTooLargeException;
use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Exceptions\Companion\InvalidEventSequenceException;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\CompanionDevice;
use Illuminate\Support\Facades\DB;

class AppendAgentRunEventsAction
{
    public const string RATE_LIMITER_NAME = 'companion-agent-run';

    public const int MAX_ATTEMPTS_PER_MINUTE = 120;

    public function __construct(
        private readonly ApplyAgentRunPlanAction $applyAgentRunPlan,
    ) {}

    /**
     * @param  list<array{sequence: int, type: string, payload: array<string, mixed>}>  $events
     * @return array{appended: int, last_sequence: int, run_status: AgentRunStatus}
     */
    public function __invoke(CompanionDevice $device, int $runId, array $events): array
    {
        return DB::transaction(function () use ($device, $runId, $events): array {
            $run = AgentRun::query()
                ->whereKey($runId)
                ->where('companion_device_id', $device->id)
                ->lockForUpdate()
                ->first();

            if ($run === null) {
                throw AgentRunNotFoundException::make();
            }

            if (! $run->isActive()) {
                throw AgentRunAlreadyFinishedException::make();
            }

            $lastSequence = (int) (AgentRunEvent::query()
                ->where('agent_run_id', $run->id)
                ->max('sequence') ?? 0);

            $now = now();
            $rows = [];
            $sessionTitle = null;
            $planPayloads = [];

            foreach ($events as $event) {
                $sequence = $event['sequence'];

                if ($sequence <= $lastSequence) {
                    throw InvalidEventSequenceException::make();
                }

                $encodedPayload = json_encode($event['payload'], JSON_THROW_ON_ERROR);

                if (strlen($encodedPayload) > AgentRunEvent::MAX_EVENT_PAYLOAD_BYTES) {
                    throw AgentRunEventPayloadTooLargeException::make();
                }

                $lastSequence = $sequence;

                if ($event['type'] === 'session_info' && is_string($event['payload']['title'] ?? null)) {
                    $trimmedTitle = trim($event['payload']['title']);
                    if ($trimmedTitle !== '') {
                        $sessionTitle = mb_substr($trimmedTitle, 0, AgentRun::MAX_SESSION_TITLE_LENGTH);
                    }
                }

                if ($event['type'] === AgentRunEvent::TYPE_PLAN) {
                    $planPayloads[] = $event['payload'];
                }

                $rows[] = [
                    'agent_run_id' => $run->id,
                    'sequence' => $sequence,
                    'type' => $event['type'],
                    'payload' => $encodedPayload,
                    'created_at' => $now,
                ];
            }

            AgentRunEvent::query()->insert($rows);

            $runUpdates = [];

            if ($run->status === AgentRunStatus::Pending) {
                $runUpdates['status'] = AgentRunStatus::Running;
                $runUpdates['started_at'] = $run->started_at ?? $now;
            }

            if ($sessionTitle !== null) {
                $runUpdates['acp_session_title'] = $sessionTitle;
            }

            if ($runUpdates !== []) {
                $run->update($runUpdates);
            }

            ($this->applyAgentRunPlan)($run, $planPayloads);

            return [
                'appended' => count($rows),
                'last_sequence' => $lastSequence,
                'run_status' => $run->refresh()->status,
            ];
        });
    }
}
