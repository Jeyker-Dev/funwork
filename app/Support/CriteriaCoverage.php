<?php

namespace App\Support;

use App\Data\Tasks\TaskCriterionData;
use App\Enums\CriterionCoverageStatus;

/**
 * Resolves the coverage of each task criterion from the evidence a run reported (ADR-033).
 */
class CriteriaCoverage
{
    /**
     * @param  list<TaskCriterionData>  $criteria
     * @param  array<int, array{index: int, evidence: list<string>, declared_not_covered: bool}>  $reported
     * @return list<array{index: int, text: string, status: string, evidence: list<string>}>
     */
    public static function build(array $criteria, array $reported): array
    {
        $byIndex = [];

        foreach ($reported as $entry) {
            $byIndex[$entry['index']] = $entry;
        }

        return array_map(static function (TaskCriterionData $criterion) use ($byIndex): array {
            $entry = $byIndex[$criterion->index] ?? null;
            $evidence = self::cleanEvidence($entry['evidence'] ?? []);

            return [
                'index' => $criterion->index,
                'text' => $criterion->text,
                'status' => self::status($evidence, (bool) ($entry['declared_not_covered'] ?? false))->value,
                'evidence' => $evidence,
            ];
        }, $criteria);
    }

    /**
     * @param  list<string>  $evidence
     */
    private static function status(array $evidence, bool $declaredNotCovered): CriterionCoverageStatus
    {
        return match (true) {
            $evidence !== [] => CriterionCoverageStatus::Covered,
            $declaredNotCovered => CriterionCoverageStatus::NotCovered,
            default => CriterionCoverageStatus::NoEvidence,
        };
    }

    /**
     * @param  list<string>  $evidence
     * @return list<string>
     */
    private static function cleanEvidence(array $evidence): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (string $item): string => trim($item), $evidence),
            static fn (string $item): bool => $item !== '',
        )));
    }
}
