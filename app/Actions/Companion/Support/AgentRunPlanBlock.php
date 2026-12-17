<?php

namespace App\Actions\Companion\Support;

use App\Enums\AcpPlanEntryStatus;
use App\Exceptions\Companion\AgentRunPlanBlockInvalidException;
use App\Exceptions\Companion\AgentRunPlanBlockMissingException;

class AgentRunPlanBlock
{
    public const string FENCE_TAG = 'keystone-plan';

    /**
     * Append task steps and fixed-format status block instructions to a run prompt.
     *
     * @param  list<string>  $stepTitles
     */
    public function appendToPrompt(string $basePrompt, array $stepTitles): string
    {
        if ($stepTitles === []) {
            return $basePrompt;
        }

        $numberedSteps = [];

        foreach (array_values($stepTitles) as $index => $title) {
            $numberedSteps[] = sprintf('%d. %s', $index + 1, $title);
        }

        $fenceOpen = '```'.self::FENCE_TAG;

        $sections = [
            $basePrompt,
            "## Task Steps\n".implode("\n", $numberedSteps),
            implode("\n", [
                '## Step Status Reporting',
                'At the very end of your final response, include a `'.self::FENCE_TAG.'` fenced JSON block reporting the status of each task step above (using the exact step title) and any extra steps you performed.',
                'Copy each step title exactly as written above, character for character. Do not translate or rephrase step titles, even when your response is in another language.',
                'Allowed status values: `pending`, `in_progress`, `completed`.',
                'Do not write anything after the closing fence.',
                '',
                $fenceOpen,
                '{',
                '  "steps": [',
                '    {"title": "Exact step title", "status": "completed"}',
                '  ]',
                '}',
                '```',
            ]),
        ];

        return implode("\n\n", array_filter($sections, static fn (string $section): bool => $section !== ''));
    }

    /**
     * Parse and strictly validate the trailing keystone-plan JSON block from final agent text.
     *
     * @return list<array{content: string, priority: ?string, status: string}>
     */
    public function parse(?string $finalText): array
    {
        $trimmed = trim((string) ($finalText ?? ''));

        if ($trimmed === '') {
            throw AgentRunPlanBlockMissingException::noResponseText();
        }

        $openingPrefix = '```'.self::FENCE_TAG;
        $markerPos = mb_strrpos($trimmed, $openingPrefix);

        if ($markerPos === false) {
            throw AgentRunPlanBlockMissingException::missingBlock();
        }

        $tail = mb_substr($trimmed, $markerPos);
        $pattern = '/^```'.preg_quote(self::FENCE_TAG, '/').'[ \t]*\R(.*?)\s*```$/s';

        if (preg_match($pattern, $tail, $matches) !== 1) {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $jsonBody = trim($matches[1]);

        if ($jsonBody === '') {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $decoded = json_decode($jsonBody, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $rawSteps = $decoded['steps'] ?? null;

        if (! is_array($rawSteps) || ! array_is_list($rawSteps) || $rawSteps === []) {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $entries = [];

        foreach ($rawSteps as $rawStep) {
            $entries[] = $this->parseStepEntry($rawStep);
        }

        return $entries;
    }

    /**
     * @return array{content: string, priority: ?string, status: string}
     */
    private function parseStepEntry(mixed $rawStep): array
    {
        if (! is_array($rawStep)) {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $rawTitle = $rawStep['title'] ?? null;
        $rawStatus = $rawStep['status'] ?? null;

        if (! is_string($rawTitle) || ! is_string($rawStatus)) {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $trimmedTitle = trim($rawTitle);
        $acpStatus = AcpPlanEntryStatus::tryFrom(trim($rawStatus));

        if ($trimmedTitle === '' || $acpStatus === null) {
            throw AgentRunPlanBlockInvalidException::malformed();
        }

        $priority = null;

        if (array_key_exists('priority', $rawStep) && $rawStep['priority'] !== null) {
            if (! is_string($rawStep['priority']) || trim($rawStep['priority']) === '') {
                throw AgentRunPlanBlockInvalidException::malformed();
            }

            $priority = trim($rawStep['priority']);
        }

        return [
            'content' => $trimmedTitle,
            'priority' => $priority,
            'status' => $acpStatus->value,
        ];
    }
}
