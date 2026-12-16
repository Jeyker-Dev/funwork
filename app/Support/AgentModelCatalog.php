<?php

namespace App\Support;

use App\Enums\AgentKind;
use App\Models\AiMessage;
use App\Models\CompanionDevice;

class AgentModelCatalog
{
    /**
     * @var array<string, int>
     */
    private const array EFFORT_ORDER = [
        'low' => 0,
        'medium' => 1,
        'high' => 2,
        'xhigh' => 3,
    ];

    /**
     * @var array<string, string>
     */
    private const array EFFORT_LABELS = [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
        'xhigh' => 'XHigh',
    ];

    private const string ID_EFFORT_PATTERN = '/-(low|medium|high|xhigh)$/i';

    private const string NAME_EFFORT_PATTERN = '/(?:\s*\((?:low|medium|high|x-?high|extra\s+high)\)|\s*[-·–—]\s*(?:low|medium|high|x-?high|extra\s+high)|\s+(?:low|medium|high|x-?high|extra\s+high))$/i';

    /**
     * Parses a model's effort from its ID suffix and derives the family label from its display name.
     *
     * @return array{id: string, name: string, family: string, effort: ?string, effortLabel: ?string}
     */
    public static function parse(string $id, string $name): array
    {
        $trimmedId = trim($id);
        $trimmedName = trim($name);

        if (preg_match(self::ID_EFFORT_PATTERN, $trimmedId, $matches) === 1) {
            $effort = strtolower($matches[1]);
            $effortLabel = self::EFFORT_LABELS[$effort];
            $strippedFamily = trim((string) preg_replace(self::NAME_EFFORT_PATTERN, '', $trimmedName));
            $family = $strippedFamily !== '' ? $strippedFamily : ($trimmedName !== '' ? $trimmedName : $trimmedId);

            return [
                'id' => $id,
                'name' => $name,
                'family' => $family,
                'effort' => $effort,
                'effortLabel' => $effortLabel,
            ];
        }

        return [
            'id' => $id,
            'name' => $name,
            'family' => $trimmedName !== '' ? $trimmedName : $trimmedId,
            'effort' => null,
            'effortLabel' => null,
        ];
    }

    /**
     * Sanitizes and caps a raw list of reported models, dropping malformed or duplicate entries.
     *
     * @param  array<int|string, mixed>  $rawModels
     * @return list<array{id: string, name: string}>
     */
    public static function sanitizeModels(
        array $rawModels,
        int $maxCount,
        int $maxIdLength,
        int $maxNameLength,
    ): array {
        $sanitized = [];
        $seenIds = [];

        foreach ($rawModels as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $rawId = $entry['id'] ?? null;
            $rawName = $entry['name'] ?? null;

            if (! is_string($rawId) || ! is_string($rawName)) {
                continue;
            }

            $id = trim($rawId);
            $name = trim($rawName);

            if (
                $id === ''
                || $name === ''
                || str_contains($id, "\0")
                || str_contains($name, "\0")
                || mb_strlen($id) > $maxIdLength
                || mb_strlen($name) > $maxNameLength
                || isset($seenIds[$id])
            ) {
                continue;
            }

            $seenIds[$id] = true;
            $sanitized[] = [
                'id' => $id,
                'name' => $name,
            ];

            if (count($sanitized) >= $maxCount) {
                break;
            }
        }

        return $sanitized;
    }

    /**
     * Groups a device's models by family in order of first appearance, sorting effort variants canonically.
     *
     * @param  list<array{id: string, name: string}>  $models
     * @return list<array{
     *     family: string,
     *     isDefault: bool,
     *     hasMultipleEfforts: bool,
     *     options: list<array{id: string, name: string, family: string, effort: ?string, effortLabel: ?string, isDefault: bool}>
     * }>
     */
    public static function groupByFamily(array $models, ?string $currentModelId = null): array
    {
        $grouped = [];

        foreach ($models as $model) {
            $parsed = self::parse($model['id'], $model['name']);
            $family = $parsed['family'];
            $isDefaultOption = $currentModelId !== null && $model['id'] === $currentModelId;

            if (! isset($grouped[$family])) {
                $grouped[$family] = [
                    'family' => $family,
                    'isDefault' => false,
                    'options' => [],
                ];
            }

            if ($isDefaultOption) {
                $grouped[$family]['isDefault'] = true;
            }

            $grouped[$family]['options'][] = [
                ...$parsed,
                'isDefault' => $isDefaultOption,
            ];
        }

        $families = [];

        foreach ($grouped as $group) {
            $options = $group['options'];
            usort($options, static function (array $left, array $right): int {
                $leftRank = $left['effort'] !== null ? (self::EFFORT_ORDER[$left['effort']] ?? 99) : 99;
                $rightRank = $right['effort'] !== null ? (self::EFFORT_ORDER[$right['effort']] ?? 99) : 99;

                return $leftRank <=> $rightRank;
            });

            $distinctEfforts = array_values(array_unique(array_filter(
                array_column($options, 'effort'),
                static fn (?string $effort): bool => $effort !== null,
            )));

            $families[] = [
                'family' => $group['family'],
                'isDefault' => $group['isDefault'],
                'hasMultipleEfforts' => count($distinctEfforts) > 1,
                'options' => $options,
            ];
        }

        return $families;
    }

    /**
     * One family per model, for agents whose model IDs carry no effort suffix.
     *
     * @param  list<array{id: string, name: string}>  $models
     * @return list<array<string, mixed>>
     */
    public static function groupFlat(array $models, ?string $currentModelId = null): array
    {
        return array_map(static function (array $model) use ($currentModelId): array {
            $isDefaultOption = $currentModelId !== null && $model['id'] === $currentModelId;
            $option = [
                'id' => $model['id'],
                'name' => $model['name'],
                'family' => $model['name'],
                'effort' => null,
                'effortLabel' => null,
                'isDefault' => $isDefaultOption,
            ];

            return [
                'family' => $model['name'],
                'isDefault' => $isDefaultOption,
                'hasMultipleEfforts' => false,
                'options' => [$option],
            ];
        }, $models);
    }

    public static function formatDisplayLabel(string $modelId, ?string $reportedName = null): string
    {
        if (filled($reportedName)) {
            $parsed = self::parse($modelId, $reportedName);

            return $parsed['effortLabel'] !== null
                ? "{$parsed['family']} ({$parsed['effortLabel']})"
                : $parsed['family'];
        }

        $parsedFromId = self::parse($modelId, $modelId);
        $baseId = $parsedFromId['effort'] !== null
            ? (string) preg_replace(self::ID_EFFORT_PATTERN, '', trim($modelId))
            : trim($modelId);
        $humanFamily = ucwords(str_replace(['-', '_'], ' ', $baseId));

        return $parsedFromId['effortLabel'] !== null
            ? "{$humanFamily} ({$parsedFromId['effortLabel']})"
            : $humanFamily;
    }

    public static function formatHeaderLabel(
        ?string $model,
        string $deviceLabel,
        ?CompanionDevice $device = null,
        AgentKind $agent = AgentKind::Antigravity,
    ): string {
        $agentLabel = $agent->label();

        if ($model === null || trim($model) === '' || $model === AiMessage::ANTIGRAVITY_MODEL_LABEL) {
            return "{$agentLabel} on {$deviceLabel}";
        }

        $reportedModel = $device?->findAgentModel($agent->toCompanionAgentCli(), $model);
        $reportedName = $reportedModel['name'] ?? null;

        $modelLabel = match ($agent) {
            AgentKind::Antigravity => self::formatDisplayLabel($model, $reportedName),
            AgentKind::ClaudeCode, AgentKind::OpenCode, AgentKind::Codex => filled($reportedName) ? $reportedName : trim($model),
        };

        return "{$agentLabel} · {$modelLabel} on {$deviceLabel}";
    }

    public static function formatDurationMs(int $milliseconds): string
    {
        if ($milliseconds < 1_000) {
            return "{$milliseconds} ms";
        }

        return number_format($milliseconds / 1_000, 2).' s';
    }
}
