<?php

use App\Enums\CriterionCoverageStatus;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function showRunWithCriteria(?string $description, ?array $coverage): array
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Checklist task', 'description' => $description]);
    $run = AgentRun::factory()->for($user)->for($project)->for($task)->create(['criteria_coverage' => $coverage]);

    return [$user, $project, $task, $run];
}

function coverageEntry(int $index, string $text, CriterionCoverageStatus $status, array $evidence = []): array
{
    return ['index' => $index, 'text' => $text, 'status' => $status->value, 'evidence' => $evidence];
}

it('shows covered criteria with their evidence', function () {
    [$user, $project, $task, $run] = showRunWithCriteria("- [ ] Parser works\n", [
        coverageEntry(0, 'Parser works', CriterionCoverageStatus::Covered, ['app/Support/TaskCriteria.php', 'it parses lines']),
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('Parser works')
        ->assertSee('app/Support/TaskCriteria.php')
        ->assertSee('it parses lines')
        ->assertSeeHtml('data-criterion-status="covered"');
});

it('shows a criterion declared not covered', function () {
    [$user, $project, $task, $run] = showRunWithCriteria("- [ ] View works\n", [
        coverageEntry(0, 'View works', CriterionCoverageStatus::NotCovered),
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSeeHtml('data-criterion-status="not_covered"')
        ->assertSee('No cubierto');
});

it('shows "sin evidencia" for a criterion without evidence, never as failed', function () {
    [$user, $project, $task, $run] = showRunWithCriteria("- [ ] Contract versioned\n", [
        coverageEntry(0, 'Contract versioned', CriterionCoverageStatus::NoEvidence),
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSeeHtml('data-criterion-status="no_evidence"')
        ->assertSee('Sin evidencia')
        ->assertDontSee('Failed');
});

it('lists the task criteria as "sin evidencia" for a run stored without coverage', function () {
    [$user, $project, $task, $run] = showRunWithCriteria("- [ ] First\n- [x] Second\n", null);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('First')
        ->assertSee('Second')
        ->assertSeeHtml('data-criterion-status="no_evidence"')
        ->assertDontSeeHtml('data-criterion-status="covered"');
});

it('says the task has no criteria and still renders the run', function () {
    [$user, $project, $task, $run] = showRunWithCriteria('Just prose.', null);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('Esta tarea no tiene criterios')
        ->assertDontSeeHtml('data-criterion-status');
});
