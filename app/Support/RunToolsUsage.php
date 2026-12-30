<?php

namespace App\Support;

readonly class RunToolsUsage
{
    /**
     * @param  list<string>  $files
     * @param  list<string>  $skills
     * @param  list<array{server: string, tool: string, outcome: string}>  $mcpCalls
     * @param  list<array{text: string, outcome: string}>  $commands
     */
    private function __construct(
        private array $files,
        private array $skills,
        private array $mcpCalls,
        private array $commands,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $timeline
     * @param  list<array{title: string, kind: string}>  $deniedPermissions
     */
    public static function fromTimeline(array $timeline, array $deniedPermissions = []): self
    {
        $files = [];
        $mcpCalls = [];
        $commands = [];

        foreach ($timeline as $entry) {
            if (($entry['type'] ?? null) !== 'tool_call') {
                continue;
            }

            $filePath = is_string($entry['filePath'] ?? null) ? $entry['filePath'] : null;

            if ($filePath !== null && ! in_array($filePath, $files, true)) {
                $files[] = $filePath;
            }

            $title = is_string($entry['title'] ?? null) ? $entry['title'] : '';
            $outcome = self::outcomeFor($entry['statusKey'] ?? null);

            match ($entry['kind'] ?? null) {
                'mcp' => $mcpCalls[] = ['server' => 'MCP', 'tool' => $title, 'outcome' => $outcome],
                'execute' => $commands[] = ['text' => $title, 'outcome' => $outcome],
                default => null,
            };
        }

        foreach ($deniedPermissions as $permission) {
            if (self::isAlreadyReported($permission, $timeline)) {
                continue;
            }

            match ($permission['kind']) {
                'mcp' => $mcpCalls[] = ['server' => 'MCP', 'tool' => $permission['title'], 'outcome' => 'denied'],
                'execute' => $commands[] = ['text' => $permission['title'], 'outcome' => 'denied'],
                default => null,
            };
        }

        return new self(
            $files,
            AskToolsUsedSanitizer::extractSkillsFromFiles($files),
            $mcpCalls,
            $commands,
        );
    }

    /**
     * @return array{
     *     files: list<string>,
     *     skills: list<string>,
     *     mcp_calls: list<array{server: string, tool: string, outcome: string}>,
     *     commands: list<array{text: string, outcome: string}>,
     * }
     */
    public function groupedToolsUsed(): array
    {
        return [
            'files' => $this->files,
            'skills' => $this->skills,
            'mcp_calls' => $this->mcpCalls,
            'commands' => $this->commands,
        ];
    }

    public function hasRichToolsUsed(): bool
    {
        return $this->skills !== [] || $this->mcpCalls !== [] || $this->commands !== [];
    }

    public function hasNoToolAccess(): bool
    {
        return false;
    }

    /**
     * @param  array{title: string, kind: string}  $permission
     * @param  list<array<string, mixed>>  $timeline
     */
    private static function isAlreadyReported(array $permission, array $timeline): bool
    {
        foreach ($timeline as $entry) {
            if (($entry['type'] ?? null) === 'tool_call'
                && ($entry['title'] ?? null) === $permission['title']
                && ($entry['kind'] ?? null) === $permission['kind']) {
                return true;
            }
        }

        return false;
    }

    private static function outcomeFor(mixed $statusKey): string
    {
        return match ($statusKey) {
            'completed' => 'allowed',
            'failed' => 'failed',
            default => 'pending',
        };
    }
}
