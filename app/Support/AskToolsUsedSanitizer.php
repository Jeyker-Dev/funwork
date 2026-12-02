<?php

namespace App\Support;

use App\Models\AiMessage;

/**
 * Normalizes and caps structured Ask tool usage (files read, derived skills,
 * MCP calls, and commands) before persisting on an AiMessage.
 */
class AskToolsUsedSanitizer
{
    private const string SKILL_PATH_PATTERN = '/(?:^|\/)\.(?:agents|claude|gemini|cursor|codex)\/skills\/([^\/]+)\/SKILL\.md$/i';

    /**
     * @param  array<int, mixed>  $topLevelFilesRead
     * @param  array<string, mixed>|null  $toolsUsed
     * @return array{files_read: list<string>, tools_used: ?array<string, mixed>}
     */
    public static function sanitize(array $topLevelFilesRead, ?array $toolsUsed): array
    {
        $nestedFiles = is_array($toolsUsed['files_read'] ?? null) ? $toolsUsed['files_read'] : [];
        $sanitizedFiles = AiMessage::sanitizeReadFiles([...$topLevelFilesRead, ...$nestedFiles]);

        $skills = self::extractSkillsFromFiles($sanitizedFiles);
        $mcpCalls = self::sanitizeMcpCalls(is_array($toolsUsed['mcp_calls'] ?? null) ? $toolsUsed['mcp_calls'] : []);
        $commands = self::sanitizeCommands(is_array($toolsUsed['commands'] ?? null) ? $toolsUsed['commands'] : []);

        $normalized = [];

        if ($skills !== []) {
            $normalized['skills'] = $skills;
        }

        if ($mcpCalls !== []) {
            $normalized['mcp_calls'] = $mcpCalls;
        }

        if ($commands !== []) {
            $normalized['commands'] = $commands;
        }

        return [
            'files_read' => $sanitizedFiles,
            'tools_used' => $normalized !== [] ? $normalized : null,
        ];
    }

    /**
     * @param  list<string>  $sanitizedFiles
     * @return list<string>
     */
    public static function extractSkillsFromFiles(array $sanitizedFiles): array
    {
        $skills = [];

        foreach ($sanitizedFiles as $path) {
            if (preg_match(self::SKILL_PATH_PATTERN, $path, $matches) !== 1) {
                continue;
            }

            $skillName = self::sanitizeSingleLine($matches[1], AiMessage::MAX_TOOL_NAME_LENGTH);

            if ($skillName === null || in_array($skillName, $skills, true)) {
                continue;
            }

            $skills[] = $skillName;

            if (count($skills) >= AiMessage::MAX_SKILLS_READ) {
                break;
            }
        }

        return $skills;
    }

    /**
     * @param  array<int, mixed>  $rawCalls
     * @return list<array{server: string, tool: string, outcome: string}>
     */
    private static function sanitizeMcpCalls(array $rawCalls): array
    {
        $sanitized = [];

        foreach ($rawCalls as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $server = is_string($entry['server'] ?? null)
                ? self::sanitizeSingleLine($entry['server'], AiMessage::MAX_TOOL_NAME_LENGTH)
                : null;
            $tool = is_string($entry['tool'] ?? null)
                ? self::sanitizeSingleLine($entry['tool'], AiMessage::MAX_TOOL_NAME_LENGTH)
                : null;
            $outcome = is_string($entry['outcome'] ?? null)
                ? strtolower(trim($entry['outcome']))
                : '';

            if ($server === null || $tool === null || ! in_array($outcome, AiMessage::ALLOWED_TOOL_OUTCOMES, true)) {
                continue;
            }

            $sanitized[] = [
                'server' => $server,
                'tool' => $tool,
                'outcome' => $outcome,
            ];

            if (count($sanitized) >= AiMessage::MAX_MCP_CALLS) {
                break;
            }
        }

        return $sanitized;
    }

    /**
     * @param  array<int, mixed>  $rawCommands
     * @return list<array{text: string, outcome: string}>
     */
    private static function sanitizeCommands(array $rawCommands): array
    {
        $sanitized = [];

        foreach ($rawCommands as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $text = is_string($entry['text'] ?? null)
                ? self::sanitizeSingleLine($entry['text'], AiMessage::MAX_COMMAND_TEXT_LENGTH)
                : null;
            $outcome = is_string($entry['outcome'] ?? null)
                ? strtolower(trim($entry['outcome']))
                : '';

            if ($text === null || ! in_array($outcome, AiMessage::ALLOWED_TOOL_OUTCOMES, true)) {
                continue;
            }

            $sanitized[] = [
                'text' => $text,
                'outcome' => $outcome,
            ];

            if (count($sanitized) >= AiMessage::MAX_COMMAND_TOOLS) {
                break;
            }
        }

        return $sanitized;
    }

    private static function sanitizeSingleLine(string $value, int $maxLength): ?string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value));
        $normalized = is_string($cleaned) ? trim($cleaned) : trim($value);

        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, $maxLength);
    }
}
