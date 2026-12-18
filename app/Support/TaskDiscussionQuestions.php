<?php

namespace App\Support;

use App\Enums\TaskStepStatus;
use App\Models\Task;
use App\Models\TaskStep;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Generates deterministic, open-ended starter questions for a task discussion without calling AI.
 */
class TaskDiscussionQuestions
{
    private const int MAX_TASK_TITLE_PREVIEW = 55;

    private const int MAX_CRITERION_PREVIEW = 65;

    private const int MAX_STEP_PREVIEW = 65;

    private const string UNCHECKED_CRITERION_PATTERN = '/^\s*(?:[-*+]|\d+[.)])\s+\[\s\]\s+(.+)$/';

    /**
     * @return list<string>
     */
    public static function forTask(Task $task): array
    {
        $taskTitle = self::preview((string) $task->title, self::MAX_TASK_TITLE_PREVIEW);
        $criteria = trim((string) $task->description);
        $steps = self::resolveSteps($task);
        $openSteps = $steps
            ->filter(static fn (TaskStep $step): bool => $step->status !== TaskStepStatus::Done)
            ->values();

        $questions = [
            self::criteriaQuestion($taskTitle, $criteria),
            self::stepsQuestion($taskTitle, $steps, $openSteps),
        ];

        $allStepsDoneWithCriteria = $criteria !== '' && $steps->isNotEmpty() && $openSteps->isEmpty();

        if (! $allStepsDoneWithCriteria) {
            $questions[] = __('What constraints, dependencies, or non-goals should we keep in mind for ":task"?', [
                'task' => $taskTitle,
            ]);
        }

        return $questions;
    }

    private static function criteriaQuestion(string $taskTitle, string $criteria): string
    {
        if ($criteria === '') {
            return __('What acceptance criteria or concrete outcome would make ":task" clearly done?', [
                'task' => $taskTitle,
            ]);
        }

        $firstCriterion = self::extractFirstOpenCriterion($criteria);

        if ($firstCriterion !== null) {
            return __('Which acceptance criteria or edge cases around ":criterion" need clarification before we settle on a plan?', [
                'criterion' => $firstCriterion,
            ]);
        }

        return __('Which acceptance criteria or edge cases in ":task" need clarification before we settle on an approach?', [
            'task' => $taskTitle,
        ]);
    }

    /**
     * @param  Collection<int, TaskStep>  $steps
     * @param  Collection<int, TaskStep>  $openSteps
     */
    private static function stepsQuestion(string $taskTitle, Collection $steps, Collection $openSteps): string
    {
        $openCount = $openSteps->count();

        if ($openCount === 1) {
            return __('How should we approach the open step ":step", and what alternatives or risks should we weigh?', [
                'step' => self::preview($openSteps->first()->title, self::MAX_STEP_PREVIEW),
            ]);
        }

        if ($openCount > 1) {
            return __('With :count open steps starting at ":step", where do you see the biggest risk or open decision?', [
                'count' => $openCount,
                'step' => self::preview($openSteps->first()->title, self::MAX_STEP_PREVIEW),
            ]);
        }

        if ($steps->isNotEmpty()) {
            return __('All :count steps are marked done — what remains to verify against ":task" before wrapping up?', [
                'count' => $steps->count(),
                'task' => $taskTitle,
            ]);
        }

        return __('What approaches or initial steps should we consider before breaking ":task" down?', [
            'task' => $taskTitle,
        ]);
    }

    /**
     * @return Collection<int, TaskStep>
     */
    private static function resolveSteps(Task $task): Collection
    {
        if ($task->relationLoaded('steps')) {
            return $task->steps;
        }

        return $task->steps()->get(['id', 'task_id', 'title', 'position', 'status']);
    }

    private static function extractFirstOpenCriterion(string $markdown): ?string
    {
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];

        foreach ($lines as $line) {
            if (preg_match(self::UNCHECKED_CRITERION_PATTERN, $line, $matches) !== 1) {
                continue;
            }

            $cleaned = Str::squish(str_replace(['`', '**', '__'], '', $matches[1]));

            if ($cleaned !== '') {
                return self::preview($cleaned, self::MAX_CRITERION_PREVIEW);
            }
        }

        return null;
    }

    private static function preview(string $text, int $maxLength): string
    {
        return Str::limit(Str::squish($text), $maxLength, '…');
    }
}
