<?php

use App\Enums\PlanRiskCategory;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function showRunWithDiff(?string $diff): Testable
{
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $run = AgentRun::factory()->for($user)->for($project)->for($task)->create(['diff' => $diff]);

    return Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run]);
}

function fileDiff(string $path): string
{
    return "diff --git a/{$path} b/{$path}\n--- a/{$path}\n+++ b/{$path}\n@@ -1 +1 @@\n+x\n";
}

it('shows each triggered category with the file that triggered it', function () {
    showRunWithDiff(fileDiff('database/migrations/2026_01_01_000000_add_x.php').fileDiff('tests/Feature/XTest.php'))
        ->assertSeeHtml('data-test="run-risk"')
        ->assertSee(PlanRiskCategory::Data->label())
        ->assertSeeHtml('data-risk-category="data"')
        ->assertSee('database/migrations/2026_01_01_000000_add_x.php');
});

it('shows several categories at once', function () {
    showRunWithDiff(fileDiff('routes/web.php').fileDiff('app/Policies/TaskPolicy.php'))
        ->assertSeeHtml('data-risk-category="public_contracts"')
        ->assertSeeHtml('data-risk-category="security"')
        ->assertSeeHtml('data-risk-category="untested"');
});

it('shows no risk section when the diff triggers no category', function (?string $diff) {
    showRunWithDiff($diff)->assertDontSeeHtml('data-test="run-risk"');
})->with([
    'no diff' => [null],
    'docs only' => [fn () => fileDiff('docs/readme.md')],
]);

it('stores no risk data for the run', function () {
    showRunWithDiff(fileDiff('routes/web.php'));

    expect(array_keys(AgentRun::query()->first()->getAttributes()))->not->toContain('risk', 'risk_categories');
});
