<?php

namespace App\Support;

use App\Data\Tasks\TaskCriterionData;
use App\Enums\AcpPlanEntryStatus;
use App\Enums\AgentPermissionStatus;
use App\Enums\CriterionCoverageStatus;
use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentRunPermission;
use App\Models\AgentRunReply;
use App\Models\TaskStep;
use Carbon\CarbonInterface;

class AgentRunPresenter
{
    private const string DEFAULT_TOOL_KIND = 'execute';

    private const int LONG_MESSAGE_CHAR_LIMIT = 800;

    private const int LONG_MESSAGE_LINE_LIMIT = 12;

    /**
     * @var list<string>
     */
    private const array RESOLVED_TOOL_STATUSES = [
        'completed',
        'failed',
        'error',
        'cancelled',
    ];

    /**
     * Build summary metrics and labels for a run row on the project runs list.
     *
     * @return array{
     *     statusLabel: string,
     *     duration: ?string,
     *     commandsCount: int,
     *     filesChangedCount: ?int,
     * }
     */
    public function listSummary(AgentRun $run): array
    {
        return [
            'statusLabel' => $run->status->label(),
            'duration' => $this->durationText($run),
            'commandsCount' => $this->commandsCount($run),
            'filesChangedCount' => $this->filesChangedCount($run),
        ];
    }

    private function durationText(AgentRun $run): ?string
    {
        if ($run->started_at !== null && $run->finished_at !== null) {
            return $run->formattedDuration();
        }

        if ($run->started_at !== null && $run->isActive()) {
            return $run->formattedElapsedDuration();
        }

        return null;
    }

    private function commandsCount(AgentRun $run): int
    {
        $resolvedKinds = [];

        foreach ($run->events as $event) {
            if ($event->type !== 'tool_call' && $event->type !== 'tool_call_update') {
                continue;
            }

            $payload = is_array($event->payload) ? $event->payload : [];
            $resolved = $this->resolveToolCallMeta($event, $payload);
            $lookupKey = $resolved['lookupKey'];

            if ($resolved['kind'] !== null || ! isset($resolvedKinds[$lookupKey])) {
                $resolvedKinds[$lookupKey] = $resolved['kind'] ?? self::DEFAULT_TOOL_KIND;
            }
        }

        return count(array_filter(
            $resolvedKinds,
            static fn (string $kind): bool => $kind === self::DEFAULT_TOOL_KIND,
        ));
    }

    private function filesChangedCount(AgentRun $run): ?int
    {
        $diffStat = is_array($run->diff_stat) ? $run->diff_stat : null;
        if ($diffStat === null) {
            return null;
        }

        foreach (['files', 'files_changed'] as $key) {
            if (is_numeric($diffStat[$key] ?? null)) {
                return (int) $diffStat[$key];
            }
        }

        return null;
    }

    /**
     * Build view data for the run timeline, usage, plan, pending approvals, and diff.
     *
     * @return array{
     *     sessionTitle: ?string,
     *     totalTokens: ?int,
     *     testEvidence: RunTestEvidence,
     *     timeline: list<array<string, mixed>>,
     *     resolvedCommands: list<array<string, mixed>>,
     *     resolvedCommandsCount: int,
     *     resolvedCommandsAllSucceeded: bool,
     *     pendingPermissions: list<AgentRunPermission>,
     *     plan: array{
     *         steps: list<array{id: int, title: string, status: TaskStepStatus, completedByRunId: ?int}>,
     *         extras: list<array{content: string, priority: ?string, status: TaskStepStatus}>,
     *         warning: ?string,
     *     },
     *     diff: array{
     *         lines: list<array{type: string, content: string}>,
     *         files: list<array{path: string, insertions: int, deletions: int}>,
     *         isTruncated: bool,
     *         hasDiff: bool,
     *     },
     *     risks: array<string, list<string>>,
     * }
     */
    public function present(AgentRun $run): array
    {
        $sessionTitle = filled($run->acp_session_title) ? $run->acp_session_title : null;
        $usage = is_array($run->usage) ? $run->usage : null;

        [$pendingPermissions, $resolvedPermissions] = $this->partitionPermissions($run);

        $timeline = [];
        $toolIndexes = [];
        $thoughtGroupNumber = 0;
        $resolvedQueue = array_values($resolvedPermissions);
        $replyQueue = $run->relationLoaded('replies')
            ? $run->replies->values()->all()
            : [];

        foreach ($run->events as $event) {
            while ($resolvedQueue !== [] && $this->shouldInsertBeforeEvent($resolvedQueue[0]->created_at, $event)) {
                $timeline[] = $this->permissionRow(array_shift($resolvedQueue));
            }

            while ($replyQueue !== [] && $this->shouldInsertBeforeEvent($replyQueue[0]->created_at, $event)) {
                $timeline[] = $this->replyRow(array_shift($replyQueue));
            }

            $payload = is_array($event->payload) ? $event->payload : [];

            if ($event->type === 'session_info') {
                $title = $payload['title'] ?? null;
                if (is_string($title) && trim($title) !== '') {
                    $sessionTitle = trim($title);
                }

                continue;
            }

            if ($event->type === 'usage') {
                $eventUsage = is_array($payload['usage'] ?? null) ? $payload['usage'] : $payload;
                if ($eventUsage !== [] && ! is_array($run->usage)) {
                    $usage = $eventUsage;
                }

                continue;
            }

            if ($event->type === 'message') {
                $chunk = $this->extractText($payload);
                $lastIndex = count($timeline) - 1;

                if ($lastIndex >= 0 && $timeline[$lastIndex]['type'] === 'message') {
                    $timeline[$lastIndex]['text'] .= $chunk;
                } else {
                    $timeline[] = [
                        'type' => 'message',
                        'key' => 'msg-'.$event->sequence,
                        'text' => $chunk,
                        'timestamp' => $event->created_at?->format('H:i:s'),
                    ];
                }

                continue;
            }

            if ($event->type === 'thought') {
                $chunk = $this->extractText($payload);
                $lastIndex = count($timeline) - 1;

                if ($lastIndex >= 0 && $timeline[$lastIndex]['type'] === 'thought') {
                    $timeline[$lastIndex]['text'] .= $chunk;
                    $timeline[$lastIndex]['chunks']++;
                } else {
                    $thoughtGroupNumber++;
                    $timeline[] = [
                        'type' => 'thought',
                        'key' => 'thought-'.$event->sequence,
                        'groupNumber' => $thoughtGroupNumber,
                        'text' => $chunk,
                        'chunks' => 1,
                        'timestamp' => $event->created_at?->format('H:i:s'),
                    ];
                }

                continue;
            }

            if ($event->type === 'tool_call' || $event->type === 'tool_call_update') {
                $this->mergeToolCall($timeline, $toolIndexes, $event, $payload);

                continue;
            }

            if ($event->type === AgentRunEvent::TYPE_PLAN) {
                continue;
            }
        }

        foreach ($resolvedQueue as $remainingPermission) {
            $timeline[] = $this->permissionRow($remainingPermission);
        }

        foreach ($replyQueue as $remainingReply) {
            $timeline[] = $this->replyRow($remainingReply);
        }

        foreach ($timeline as $index => $entry) {
            if ($entry['type'] === 'message') {
                $cleanText = AiReplyFormatter::stripLocalFileLinks($entry['text']);
                $timeline[$index]['text'] = $cleanText;
                $timeline[$index]['isLong'] = mb_strlen($cleanText) > self::LONG_MESSAGE_CHAR_LIMIT
                    || substr_count($cleanText, "\n") >= self::LONG_MESSAGE_LINE_LIMIT;
            }
        }

        $diff = $this->parseDiff($run->diff);
        $testEvidence = RunTestEvidence::fromTimeline($timeline);
        [$visibleTimeline, $resolvedCommands, $resolvedCommandsAllSucceeded] = $this->partitionResolvedCommands($timeline);
        $resolvedCommandsCount = count($resolvedCommands);

        return [
            'sessionTitle' => $sessionTitle,
            'totalTokens' => $this->totalTokens($usage),
            'timeline' => $visibleTimeline,
            'testEvidence' => $testEvidence,
            'resolvedCommands' => $this->groupResolvedCommands($resolvedCommands),
            'resolvedCommandsCount' => $resolvedCommandsCount,
            'resolvedCommandsAllSucceeded' => $resolvedCommandsAllSucceeded,
            'pendingPermissions' => $pendingPermissions,
            'plan' => $this->presentPlan($run),
            'criteria' => $this->presentCriteria($run),
            'diff' => $diff,
            'risks' => RunRiskRules::fromParsedDiff($diff),
        ];
    }

    /**
     * Stored coverage wins; runs without it list the task criteria as having no evidence.
     *
     * @return list<array{text: string, status: string, evidence: list<string>}>
     */
    private function presentCriteria(AgentRun $run): array
    {
        if (is_array($run->criteria_coverage)) {
            return array_map(static fn (array $entry): array => [
                'text' => (string) $entry['text'],
                'status' => (string) $entry['status'],
                'evidence' => array_values($entry['evidence'] ?? []),
            ], $run->criteria_coverage);
        }

        return array_map(static fn (TaskCriterionData $criterion): array => [
            'text' => $criterion->text,
            'status' => CriterionCoverageStatus::NoEvidence->value,
            'evidence' => [],
        ], TaskCriteria::fromMarkdown($run->task?->description));
    }

    /**
     * @param  list<array<string, mixed>>  $timeline
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: bool}
     */
    private function partitionResolvedCommands(array $timeline): array
    {
        $visibleTimeline = [];
        $resolvedCommands = [];
        $allSucceeded = true;

        foreach ($timeline as $entry) {
            $isResolvedCommand = $entry['type'] === 'tool_call'
                && ($entry['kind'] ?? null) === self::DEFAULT_TOOL_KIND
                && in_array($entry['statusKey'] ?? '', self::RESOLVED_TOOL_STATUSES, true);

            if (! $isResolvedCommand) {
                $visibleTimeline[] = $entry;

                continue;
            }

            if (($entry['statusKey'] ?? '') !== 'completed') {
                $allSucceeded = false;
            }

            $resolvedCommands[] = $entry;
        }

        return [$visibleTimeline, $resolvedCommands, $allSucceeded];
    }

    /**
     * @param  list<array<string, mixed>>  $resolvedCommands
     * @return list<array<string, mixed>>
     */
    private function groupResolvedCommands(array $resolvedCommands): array
    {
        $grouped = [];
        $indexes = [];

        foreach ($resolvedCommands as $command) {
            $groupKey = ($command['title'] ?? '')."\0".($command['statusKey'] ?? '');

            if (isset($indexes[$groupKey])) {
                $grouped[$indexes[$groupKey]]['count']++;

                continue;
            }

            $indexes[$groupKey] = count($grouped);
            $command['count'] = 1;
            $grouped[] = $command;
        }

        return $grouped;
    }

    /**
     * @return array{
     *     steps: list<array{id: int, title: string, status: TaskStepStatus, completedByRunId: ?int}>,
     *     extras: list<array{content: string, priority: ?string, status: TaskStepStatus}>,
     *     warning: ?string,
     * }
     */
    private function presentPlan(AgentRun $run): array
    {
        $steps = ($run->task?->steps ?? collect())
            ->map(static fn (TaskStep $step): array => [
                'id' => $step->id,
                'title' => $step->title,
                'status' => $step->status,
                'completedByRunId' => $step->completed_by_run_id,
            ])
            ->values()
            ->all();

        $rawExtras = is_array($run->plan_extras) ? $run->plan_extras : [];
        $extras = [];

        foreach ($rawExtras as $entry) {
            if (! is_array($entry) || ! is_string($entry['content'] ?? null)) {
                continue;
            }

            $content = trim($entry['content']);
            if ($content === '') {
                continue;
            }

            $rawPriority = $entry['priority'] ?? null;
            $rawStatus = $entry['status'] ?? null;

            $extras[] = [
                'content' => $content,
                'priority' => is_string($rawPriority) && trim($rawPriority) !== '' ? trim($rawPriority) : null,
                'status' => is_string($rawStatus)
                    ? (AcpPlanEntryStatus::tryFrom(trim($rawStatus))?->toTaskStepStatus() ?? TaskStepStatus::Pending)
                    : TaskStepStatus::Pending,
            ];
        }

        $warning = filled($run->plan_warning) ? trim((string) $run->plan_warning) : null;

        return [
            'steps' => $steps,
            'extras' => $extras,
            'warning' => $warning,
        ];
    }

    public function allowOptionId(AgentRunPermission $permission): ?string
    {
        return $permission->allowOptionId();
    }

    public function rejectOptionId(AgentRunPermission $permission): ?string
    {
        return $permission->rejectOptionId();
    }

    /**
     * @return array{0: list<AgentRunPermission>, 1: list<AgentRunPermission>}
     */
    private function partitionPermissions(AgentRun $run): array
    {
        $pending = [];
        $resolved = [];

        foreach ($run->permissions as $permission) {
            if ($permission->isPending() && ! $permission->isExpired()) {
                $pending[] = $permission;
            } else {
                $resolved[] = $permission;
            }
        }

        return [$pending, $resolved];
    }

    private function shouldInsertBeforeEvent(?CarbonInterface $itemCreatedAt, AgentRunEvent $event): bool
    {
        if ($itemCreatedAt === null || $event->created_at === null) {
            return false;
        }

        return $itemCreatedAt->lt($event->created_at);
    }

    /**
     * @return array<string, mixed>
     */
    private function replyRow(AgentRunReply $reply): array
    {
        return [
            'type' => 'reply',
            'key' => 'reply-'.$reply->id,
            'author' => $reply->user?->name ?? 'You',
            'text' => $reply->body,
            'delivered' => $reply->delivered_at !== null,
            'timestamp' => $reply->created_at?->format('H:i:s'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function permissionRow(AgentRunPermission $permission): array
    {
        $effectiveStatus = $permission->isPending() && $permission->isExpired()
            ? AgentPermissionStatus::Expired
            : $permission->status;

        return [
            'type' => 'permission',
            'key' => 'perm-'.$permission->id,
            'permissionId' => $permission->id,
            'title' => $permission->title,
            'status' => $effectiveStatus,
            'statusLabel' => $effectiveStatus->label(),
            'timestamp' => ($permission->decided_at ?? $permission->created_at)?->format('H:i:s'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{toolCallId: ?string, lookupKey: string, kind: ?string}
     */
    private function resolveToolCallMeta(AgentRunEvent $event, array $payload): array
    {
        $rawCallId = $payload['toolCallId'] ?? null;
        $toolCallId = is_string($rawCallId) && $rawCallId !== '' ? $rawCallId : null;
        $lookupKey = $toolCallId ?? 'seq-'.$event->sequence;
        $kind = is_string($payload['kind'] ?? null) && trim($payload['kind']) !== ''
            ? strtolower(trim($payload['kind']))
            : null;

        return [
            'toolCallId' => $toolCallId,
            'lookupKey' => $lookupKey,
            'kind' => $kind,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $timeline
     * @param  array<string, int>  $toolIndexes
     * @param  array<string, mixed>  $payload
     */
    private function mergeToolCall(array &$timeline, array &$toolIndexes, AgentRunEvent $event, array $payload): void
    {
        $meta = $this->resolveToolCallMeta($event, $payload);
        $toolCallId = $meta['toolCallId'];
        $lookupKey = $meta['lookupKey'];
        $kind = $meta['kind'];
        $title = $this->extractToolTitle($payload);
        $outputText = $this->extractOutputText($payload);
        $rawStatus = is_string($payload['status'] ?? null) && trim($payload['status']) !== ''
            ? strtolower(trim($payload['status']))
            : null;
        $filePath = $this->relativeToWorktree($this->extractFilePath($payload), $event->agent_run_id);

        if (isset($toolIndexes[$lookupKey])) {
            $index = $toolIndexes[$lookupKey];
            if ($kind !== null) {
                $timeline[$index]['kind'] = $kind;
            }
            if ($title !== null) {
                $timeline[$index]['title'] = $title;
            }
            if ($rawStatus !== null) {
                $timeline[$index]['statusKey'] = $rawStatus;
                $timeline[$index]['statusLabel'] = $this->formatToolStatus($rawStatus);
            }
            if ($filePath !== null) {
                $timeline[$index]['filePath'] = $filePath;
            }
            if ($outputText !== '') {
                $timeline[$index]['outputText'] = $outputText;
            }

            return;
        }

        $toolIndexes[$lookupKey] = count($timeline);
        $resolvedStatus = $rawStatus ?? 'in_progress';

        $timeline[] = [
            'type' => 'tool_call',
            'key' => 'tool-'.$lookupKey,
            'toolCallId' => $toolCallId ?? $lookupKey,
            'kind' => $kind ?? self::DEFAULT_TOOL_KIND,
            'title' => $title ?? 'Tool call',
            'statusKey' => $resolvedStatus,
            'statusLabel' => $this->formatToolStatus($resolvedStatus),
            'filePath' => $filePath,
            'outputText' => $outputText,
            'timestamp' => $event->created_at?->format('H:i:s'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractOutputText(array $payload): string
    {
        if (is_string($payload['rawOutput'] ?? null) && trim($payload['rawOutput']) !== '') {
            return $payload['rawOutput'];
        }

        $texts = [];
        foreach (is_array($payload['content'] ?? null) ? $payload['content'] : [] as $block) {
            if (! is_array($block) || ! is_array($block['content'] ?? null)) {
                continue;
            }

            $text = $block['content']['text'] ?? null;
            if (is_string($text) && $text !== '') {
                $texts[] = $text;
            }
        }

        return implode("\n", $texts);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractText(array $payload): string
    {
        if (is_string($payload['text'] ?? null)) {
            return $payload['text'];
        }

        $nested = $payload['content']['text'] ?? null;

        return is_string($nested) ? $nested : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    /**
     * Strip the companion's local worktree prefix so paths read as repository paths.
     */
    private function relativeToWorktree(?string $path, int $runId): ?string
    {
        if ($path === null) {
            return null;
        }

        $marker = '/run-'.$runId.'/';
        $position = strrpos($path, $marker);

        return $position === false ? $path : substr($path, $position + strlen($marker));
    }

    private function extractToolTitle(array $payload): ?string
    {
        foreach (['title', 'name'] as $key) {
            if (is_string($payload[$key] ?? null) && trim($payload[$key]) !== '') {
                return trim($payload[$key]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractFilePath(array $payload): ?string
    {
        $locations = $payload['locations'] ?? null;
        if (is_array($locations)) {
            foreach ($locations as $location) {
                if (is_array($location) && is_string($location['path'] ?? null) && trim($location['path']) !== '') {
                    return trim($location['path']);
                }
            }
        }

        $rawInput = $payload['rawInput'] ?? null;
        if (is_array($rawInput)) {
            foreach (['file_path', 'path', 'TargetFile'] as $key) {
                if (is_string($rawInput[$key] ?? null) && trim($rawInput[$key]) !== '') {
                    return trim($rawInput[$key]);
                }
            }
        }

        $content = $payload['content'] ?? null;
        if (is_array($content)) {
            foreach ($content as $block) {
                if (is_array($block) && is_string($block['path'] ?? null) && trim($block['path']) !== '') {
                    return trim($block['path']);
                }
            }
        }

        return null;
    }

    private function formatToolStatus(string $status): string
    {
        return match ($status) {
            'completed' => 'Completed',
            'in_progress' => 'In progress',
            'pending' => 'Pending',
            'failed', 'error' => 'Failed',
            'cancelled' => 'Cancelled',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    /**
     * @param  array<string, mixed>|null  $usage
     */
    private function totalTokens(?array $usage): ?int
    {
        if ($usage === null || $usage === []) {
            return null;
        }

        foreach (['total_tokens', 'totalTokens'] as $key) {
            if (is_numeric($usage[$key] ?? null)) {
                return (int) $usage[$key];
            }
        }

        $input = $usage['input_tokens'] ?? $usage['inputTokens'] ?? null;
        $output = $usage['output_tokens'] ?? $usage['outputTokens'] ?? null;

        if (! is_numeric($input) && ! is_numeric($output)) {
            return null;
        }

        return (int) ($input ?? 0) + (int) ($output ?? 0);
    }

    /**
     * @return array{
     *     lines: list<array{type: string, content: string}>,
     *     files: list<array{path: string, insertions: int, deletions: int}>,
     *     isTruncated: bool,
     *     hasDiff: bool,
     * }
     */
    public function parseDiff(?string $diff): array
    {
        $raw = (string) ($diff ?? '');
        $trimmed = trim($raw);

        if ($trimmed === '') {
            return [
                'lines' => [],
                'files' => [],
                'isTruncated' => false,
                'hasDiff' => false,
            ];
        }

        $rawLines = preg_split('/\r\n|\n|\r/', rtrim($raw)) ?: [];
        $lines = [];
        $files = [];
        $currentFileIndex = null;

        foreach ($rawLines as $line) {
            if (str_starts_with($line, 'diff --git ')) {
                $path = $this->parseDiffGitPath($line);
                if ($path !== null) {
                    $files[] = ['path' => $path, 'insertions' => 0, 'deletions' => 0];
                    $currentFileIndex = count($files) - 1;
                }
                $lines[] = ['type' => 'header', 'content' => $line];

                continue;
            }

            if (str_starts_with($line, '+++ ')) {
                $candidate = trim(substr($line, 4));
                if ($candidate !== '/dev/null' && str_starts_with($candidate, 'b/')) {
                    $candidate = substr($candidate, 2);
                }

                if ($currentFileIndex === null && $candidate !== '' && $candidate !== '/dev/null') {
                    $files[] = ['path' => $candidate, 'insertions' => 0, 'deletions' => 0];
                    $currentFileIndex = count($files) - 1;
                }

                $lines[] = ['type' => 'header', 'content' => $line];

                continue;
            }

            if (str_starts_with($line, '--- ') || str_starts_with($line, 'index ') || str_starts_with($line, 'new file mode ') || str_starts_with($line, 'deleted file mode ')) {
                $lines[] = ['type' => 'header', 'content' => $line];

                continue;
            }

            if (str_starts_with($line, '@@')) {
                $lines[] = ['type' => 'hunk', 'content' => $line];

                continue;
            }

            if (str_starts_with($line, '+')) {
                if ($currentFileIndex !== null) {
                    $files[$currentFileIndex]['insertions']++;
                }
                $lines[] = ['type' => 'add', 'content' => $line];

                continue;
            }

            if (str_starts_with($line, '-')) {
                if ($currentFileIndex !== null) {
                    $files[$currentFileIndex]['deletions']++;
                }
                $lines[] = ['type' => 'remove', 'content' => $line];

                continue;
            }

            $lines[] = ['type' => 'context', 'content' => $line];
        }

        return [
            'lines' => $lines,
            'files' => $files,
            'isTruncated' => strlen($raw) >= AgentRun::MAX_DIFF_BYTES - 3,
            'hasDiff' => true,
        ];
    }

    private function parseDiffGitPath(string $headerLine): ?string
    {
        if (preg_match('/^diff --git a\/(.+?) b\/(.+)$/', $headerLine, $matches) !== 1) {
            return null;
        }

        return $matches[2] !== '' ? $matches[2] : $matches[1];
    }
}
