<?php

use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CriterionCoverageStatus;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function startRunWithCriteria(?string $description): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Criteria task', 'description' => $description]);
    $token = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()->for($user)->withPlainTextToken($token)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    return [$token, app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity)];
}

const CRITERIA_DESCRIPTION = "- [ ] Parser reads criteria\n- [ ] View shows checklist\n- [ ] Contract versioned\n";

it('stores coverage from contract v2 evidence, telling covered, not covered and no evidence apart', function () {
    [$token, $run] = startRunWithCriteria(CRITERIA_DESCRIPTION);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
            'contract_version' => 2,
            'criteria_evidence' => [
                ['index' => 0, 'evidence' => ['app/Support/TaskCriteria.php'], 'declared_not_covered' => false],
                ['index' => 1, 'evidence' => [], 'declared_not_covered' => true],
            ],
        ])
        ->assertSuccessful();

    expect($run->fresh()->criteria_coverage)->toBe([
        ['index' => 0, 'text' => 'Parser reads criteria', 'status' => CriterionCoverageStatus::Covered->value, 'evidence' => ['app/Support/TaskCriteria.php']],
        ['index' => 1, 'text' => 'View shows checklist', 'status' => CriterionCoverageStatus::NotCovered->value, 'evidence' => []],
        ['index' => 2, 'text' => 'Contract versioned', 'status' => CriterionCoverageStatus::NoEvidence->value, 'evidence' => []],
    ]);
});

it('never counts a self-report without evidence as covered', function () {
    [$token, $run] = startRunWithCriteria(CRITERIA_DESCRIPTION);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
            'contract_version' => 2,
            'criteria_evidence' => [['index' => 0, 'evidence' => ['  '], 'declared_not_covered' => false]],
        ])
        ->assertSuccessful();

    expect(collect($run->fresh()->criteria_coverage)->pluck('status')->unique()->all())
        ->toBe([CriterionCoverageStatus::NoEvidence->value]);
});

it('leaves coverage empty for a v1 finish payload', function () {
    [$token, $run] = startRunWithCriteria(CRITERIA_DESCRIPTION);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), ['status' => AgentRunStatus::Completed->value])
        ->assertSuccessful();

    expect($run->fresh()->criteria_coverage)->toBeNull();
});

it('produces no coverage for a task without criteria', function () {
    [$token, $run] = startRunWithCriteria('Just prose.');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
            'contract_version' => 2,
            'criteria_evidence' => [],
        ])
        ->assertSuccessful();

    expect($run->fresh()->criteria_coverage)->toBeNull();
});

it('rejects a malformed criteria_evidence payload', function (array $payload) {
    [$token, $run] = startRunWithCriteria(CRITERIA_DESCRIPTION);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(route('companion.runs.finish', ['run' => $run->id]), [
            'status' => AgentRunStatus::Completed->value,
            'contract_version' => 2,
            'criteria_evidence' => [$payload],
        ])
        ->assertUnprocessable();
})->with([
    'negative index' => [['index' => -1, 'evidence' => []]],
    'evidence not a list of strings' => [['index' => 0, 'evidence' => [['x']]]],
]);

it('asks the agent for a keystone-criteria block only when the task has criteria', function () {
    [, $withCriteria] = startRunWithCriteria(CRITERIA_DESCRIPTION);
    [, $without] = startRunWithCriteria('Just prose.');

    expect($withCriteria->formattedPrompt())
        ->toContain('```keystone-criteria')
        ->toContain('0. Parser reads criteria')
        ->and($without->formattedPrompt())->not->toContain('keystone-criteria');
});
