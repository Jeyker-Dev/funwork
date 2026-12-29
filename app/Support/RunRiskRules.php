<?php

namespace App\Support;

use App\Enums\PlanRiskCategory;

/**
 * Computes, from a stored run diff, the high-risk categories it triggers and the files that caused each (ADR-032).
 */
class RunRiskRules
{
    private const string LOCK_CALL = 'lockForUpdate';

    private const string APP_PREFIX = 'app/';

    private const string TESTS_PREFIX = 'tests/';

    /**
     * @var array<string, list<string>>
     */
    private const array PATH_PATTERNS = [
        'data' => ['#^database/migrations/#'],
        'security' => ['#Policy|Middleware|Auth|Token|permission#', '#^config/auth\.php$#'],
        'public_contracts' => ['#^(routes/|app/Http/Requests/Companion/|app/Data/Companion/|app/Mcp/)#'],
        'concurrency' => ['#^app/Jobs/|Job\.php$|Lock|Queue#'],
        'delivery_environment' => ['#^(\.github/|scripts/|compose[^/]*\.ya?ml$|Dockerfile$|composer\.json$|package\.json$)#'],
    ];

    /**
     * @param  list<PlanRiskCategory>  $agentOpinion  Categories the agent adds; they never remove a rule-based one.
     * @return array<string, list<string>> Category value => files that triggered it (empty for opinion-only).
     */
    public static function fromDiff(?string $diff, array $agentOpinion = []): array
    {
        return self::fromParsedDiff((new AgentRunPresenter)->parseDiff($diff), $agentOpinion);
    }

    /**
     * @param  array{files: list<array{path: string, insertions: int, deletions: int}>, lines: list<array{type: string, content: string}>}  $parsed  Output of AgentRunPresenter::parseDiff().
     * @param  list<PlanRiskCategory>  $agentOpinion
     * @return array<string, list<string>>
     */
    public static function fromParsedDiff(array $parsed, array $agentOpinion = []): array
    {
        $paths = array_column($parsed['files'], 'path');

        $categories = [];

        foreach ($paths as $path) {
            foreach (self::pathCategories($path) as $category) {
                $categories[$category][] = $path;
            }
        }

        foreach (self::lockingPaths($parsed['lines']) as $path) {
            $categories[PlanRiskCategory::Concurrency->value][] = $path;
        }

        $untested = self::untestedPaths($paths);
        if ($untested !== []) {
            $categories[PlanRiskCategory::Untested->value] = $untested;
        }

        foreach ($agentOpinion as $category) {
            if (in_array($category, [PlanRiskCategory::None, PlanRiskCategory::Large], true)) {
                continue;
            }

            $categories[$category->value] ??= [];
        }

        return array_map(static fn (array $files): array => array_values(array_unique($files)), $categories);
    }

    /**
     * @return list<string>
     */
    private static function pathCategories(string $path): array
    {
        if (str_starts_with($path, self::TESTS_PREFIX)) {
            return [];
        }

        $matched = [];

        foreach (self::PATH_PATTERNS as $category => $patterns) {
            if (array_any($patterns, static fn (string $pattern): bool => preg_match($pattern, $path) === 1)) {
                $matched[] = $category;
            }
        }

        return $matched;
    }

    /**
     * @param  list<array{type: string, content: string}>  $lines
     * @return list<string>
     */
    private static function lockingPaths(array $lines): array
    {
        $current = null;
        $paths = [];

        foreach ($lines as $line) {
            if ($line['type'] === 'header' && str_starts_with($line['content'], 'diff --git ')) {
                $current = preg_match('/ b\/(.+)$/', $line['content'], $matches) === 1 ? $matches[1] : null;

                continue;
            }

            if ($current !== null && $line['type'] === 'add' && str_contains($line['content'], self::LOCK_CALL)) {
                $paths[] = $current;
            }
        }

        return $paths;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function untestedPaths(array $paths): array
    {
        if (array_any($paths, static fn (string $path): bool => str_starts_with($path, self::TESTS_PREFIX))) {
            return [];
        }

        return array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, self::APP_PREFIX)));
    }
}
