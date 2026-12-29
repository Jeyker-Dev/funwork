<?php

namespace App\Support;

use App\Data\Tasks\TaskCriterionData;
use Illuminate\Support\Str;

/**
 * Extracts the acceptance criteria (markdown checklist lines) of a task description.
 */
class TaskCriteria
{
    private const string CRITERION_PATTERN = '/^\s*(?:[-*+]|\d+[.)])\s+\[([ xX])\]\s+(.+)$/';

    private const string FENCE_PATTERN = '/^\s*(```|~~~)/';

    /**
     * Index matches MarkdownChecklist::toggle: the N-th checklist line outside code fences.
     *
     * @return list<TaskCriterionData>
     */
    public static function fromMarkdown(?string $markdown): array
    {
        if ($markdown === null || trim($markdown) === '') {
            return [];
        }

        $criteria = [];
        $inFence = false;

        foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: [] as $line) {
            if (preg_match(self::FENCE_PATTERN, $line) === 1) {
                $inFence = ! $inFence;

                continue;
            }

            if ($inFence || preg_match(self::CRITERION_PATTERN, $line, $matches) !== 1) {
                continue;
            }

            $criteria[] = new TaskCriterionData(
                index: count($criteria),
                text: Str::squish(str_replace(['`', '**', '__'], '', $matches[2])),
                checked: strtolower($matches[1]) === 'x',
            );
        }

        return $criteria;
    }

    public static function firstOpenText(?string $markdown): ?string
    {
        foreach (self::fromMarkdown($markdown) as $criterion) {
            if (! $criterion->checked && $criterion->text !== '') {
                return $criterion->text;
            }
        }

        return null;
    }
}
