<?php

namespace App\Actions\RunBriefs;

use App\Enums\RunBriefStatus;
use App\Exceptions\RunBriefs\RunBriefNotConfirmedException;
use App\Exceptions\RunBriefs\RunBriefTaskMismatchException;
use App\Models\AgentRun;
use App\Models\RunBrief;
use App\Models\TaskStep;

class SnapshotRunBriefAction
{
    public function __invoke(AgentRun $agentRun, RunBrief $runBrief): AgentRun
    {
        if ($runBrief->status !== RunBriefStatus::Confirmed) {
            throw RunBriefNotConfirmedException::make();
        }

        if ($runBrief->task_id !== $agentRun->task_id) {
            throw RunBriefTaskMismatchException::make();
        }

        $task = $runBrief->task;

        $snapshot = [
            'run_brief_id' => $runBrief->id,
            'ai_conversation_id' => $runBrief->ai_conversation_id,
            'content' => $runBrief->content,
            'sources' => array_values($runBrief->sources ?? []),
            'confirmed_at' => $runBrief->confirmed_at?->toIso8601String(),
            'acceptance_criteria' => (string) ($task->description ?? ''),
            'steps' => $task->steps()
                ->get(['id', 'title', 'position', 'status'])
                ->map(static fn (TaskStep $step): array => [
                    'title' => $step->title,
                    'position' => $step->position,
                    'status' => $step->status->value,
                ])
                ->values()
                ->all(),
        ];

        $agentRun->update([
            'brief' => $snapshot,
        ]);

        return $agentRun->refresh();
    }
}
