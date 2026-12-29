<?php

namespace App\Actions\Companion\Support;

use App\Data\Tasks\TaskCriterionData;

class AgentRunCriteriaBlock
{
    public const string FENCE_TAG = 'keystone-criteria';

    /**
     * Append acceptance criteria and the evidence reporting instructions to a run prompt.
     *
     * @param  list<TaskCriterionData>  $criteria
     */
    public function appendToPrompt(string $basePrompt, array $criteria): string
    {
        if ($criteria === []) {
            return $basePrompt;
        }

        $numbered = array_map(
            static fn (TaskCriterionData $criterion): string => $criterion->index.'. '.$criterion->text,
            $criteria,
        );

        $section = implode("\n", [
            '## Acceptance Criteria',
            implode("\n", $numbered),
            '',
            '## Criteria Evidence Reporting',
            'After the step status block, include a `'.self::FENCE_TAG.'` fenced JSON block with one entry per criterion index above.',
            'Evidence must be a file path you changed or the exact name of a test you added. Claims without such evidence are ignored.',
            'Set `"covered": false` for a criterion you did not address.',
            '',
            '```'.self::FENCE_TAG,
            '{',
            '  "criteria": [',
            '    {"index": 0, "covered": true, "evidence": ["app/Example.php", "it does the thing"]}',
            '  ]',
            '}',
            '```',
        ]);

        return $basePrompt."\n\n".$section;
    }
}
