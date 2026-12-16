<?php

namespace App\Actions\Companion;

use App\Actions\Companion\Support\AgentRunPlanBlock;
use App\Exceptions\Companion\AgentRunPlanBlockInvalidException;
use App\Exceptions\Companion\AgentRunPlanBlockMissingException;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\TaskStep;

class SyncAgentRunPlanFromOutputAction
{
    public function __construct(
        private readonly AgentRunPlanBlock $planBlock,
        private readonly ApplyAgentRunPlanAction $applyAgentRunPlan,
    ) {}

    public function __invoke(AgentRun $run): void
    {
        if ($run->agent->supportsAcpPlan()) {
            return;
        }

        $hasNativePlanEvents = AgentRunEvent::query()
            ->where('agent_run_id', $run->id)
            ->where('type', AgentRunEvent::TYPE_PLAN)
            ->exists();

        if ($hasNativePlanEvents) {
            return;
        }

        $hasTaskSteps = TaskStep::query()
            ->where('task_id', $run->task_id)
            ->exists();

        if (! $hasTaskSteps) {
            return;
        }

        $finalText = $this->extractFinalMessageText($run);

        try {
            $entries = $this->planBlock->parse($finalText);
        } catch (AgentRunPlanBlockMissingException|AgentRunPlanBlockInvalidException $exception) {
            $run->update([
                'plan_warning' => mb_substr($exception->getMessage(), 0, AgentRun::MAX_PLAN_WARNING_LENGTH),
            ]);

            return;
        }

        ($this->applyAgentRunPlan)($run, [['entries' => $entries]]);
    }

    private function extractFinalMessageText(AgentRun $run): ?string
    {
        $events = AgentRunEvent::query()
            ->where('agent_run_id', $run->id)
            ->orderBy('sequence')
            ->get(['sequence', 'type', 'payload']);

        $currentMessage = '';
        $lastMessage = null;

        foreach ($events as $event) {
            if ($event->type === 'usage' || $event->type === 'session_info') {
                continue;
            }

            if ($event->type === 'message') {
                $payload = is_array($event->payload) ? $event->payload : [];
                $currentMessage .= $this->extractTextChunk($payload);

                continue;
            }

            if ($currentMessage !== '') {
                $lastMessage = $currentMessage;
                $currentMessage = '';
            }
        }

        if ($currentMessage !== '') {
            $lastMessage = $currentMessage;
        }

        return $lastMessage;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractTextChunk(array $payload): string
    {
        if (is_string($payload['text'] ?? null)) {
            return $payload['text'];
        }

        $nested = $payload['content']['text'] ?? null;

        return is_string($nested) ? $nested : '';
    }
}
