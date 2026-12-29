<?php

use App\Enums\CriterionCoverageStatus;
use App\Models\AgentRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('keeps runs without coverage valid', function () {
    $run = AgentRun::factory()->create();

    expect($run->fresh()->criteria_coverage)->toBeNull();
});

it('treats a run stored before the column had data as having no coverage', function () {
    $run = AgentRun::factory()->create();

    DB::table('agent_runs')->where('id', $run->id)->update(['criteria_coverage' => null]);

    expect(AgentRun::query()->findOrFail($run->id)->criteria_coverage)->toBeNull();
});

it('persists per-criterion state and evidence with the run', function () {
    $coverage = [
        ['index' => 0, 'text' => 'Parser', 'status' => CriterionCoverageStatus::Covered->value, 'evidence' => ['app/Support/TaskCriteria.php']],
        ['index' => 1, 'text' => 'View', 'status' => CriterionCoverageStatus::NoEvidence->value, 'evidence' => []],
    ];

    $run = AgentRun::factory()->create(['criteria_coverage' => $coverage]);

    expect($run->fresh()->criteria_coverage)->toBe($coverage);
});

it('exposes the coverage statuses', function () {
    expect(CriterionCoverageStatus::cases())->toHaveCount(3)
        ->and(CriterionCoverageStatus::from('no_evidence'))->toBe(CriterionCoverageStatus::NoEvidence);
});
