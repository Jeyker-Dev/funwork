<?php

use App\Enums\PlanRiskCategory;
use App\Support\RunRiskRules;

/**
 * @param  array<string, list<string>>  $files  path => added lines
 */
function runDiff(array $files): string
{
    $diff = '';

    foreach ($files as $path => $addedLines) {
        $diff .= "diff --git a/{$path} b/{$path}\nindex 111..222 100644\n--- a/{$path}\n+++ b/{$path}\n@@ -1,1 +1,1 @@\n";

        foreach ($addedLines as $line) {
            $diff .= "+{$line}\n";
        }
    }

    return $diff;
}

it('returns no categories for an empty or missing diff', function (?string $diff) {
    expect(RunRiskRules::fromDiff($diff))->toBe([]);
})->with([
    'null' => [null],
    'empty' => [''],
]);

it('returns no categories when the diff triggers no rule', function () {
    $diff = runDiff([
        'docs/README.md' => ['text'],
        'resources/views/welcome.blade.php' => ['<p>hi</p>'],
    ]);

    expect(RunRiskRules::fromDiff($diff))->toBe([]);
});

it('flags data for migrations', function () {
    $diff = runDiff(['database/migrations/2026_01_01_000000_add_x.php' => ['x']]);

    expect(RunRiskRules::fromDiff($diff))->toHaveKey(PlanRiskCategory::Data->value)
        ->and(RunRiskRules::fromDiff($diff)[PlanRiskCategory::Data->value])
        ->toBe(['database/migrations/2026_01_01_000000_add_x.php']);
});

it('flags security for policy, middleware, auth, token and permission paths and config/auth.php', function (string $path) {
    $diff = runDiff([$path => ['x']]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::Security->value] ?? [])->toBe([$path]);
})->with([
    'policy' => ['app/Policies/TaskPolicy.php'],
    'middleware' => ['app/Http/Middleware/EnsureX.php'],
    'auth' => ['app/Actions/Auth/LoginAction.php'],
    'token' => ['app/Support/TokenIssuer.php'],
    'permission' => ['app/Services/permission-map.php'],
    'config auth' => ['config/auth.php'],
]);

it('flags public contracts for routes, companion requests and data, and mcp', function (string $path) {
    $diff = runDiff([$path => ['x']]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::PublicContracts->value] ?? [])->toBe([$path]);
})->with([
    'routes' => ['routes/web.php'],
    'companion request' => ['app/Http/Requests/Companion/StoreX.php'],
    'companion data' => ['app/Data/Companion/RunData.php'],
    'mcp' => ['app/Mcp/Tools/ListX.php'],
]);

it('flags concurrency for job, lock and queue paths', function (string $path) {
    $diff = runDiff([$path => ['x']]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::Concurrency->value] ?? [])->toBe([$path]);
})->with([
    'job directory' => ['app/Jobs/SyncX.php'],
    'job class' => ['app/Actions/Sync/RunSyncJob.php'],
    'lock' => ['app/Support/LockManager.php'],
    'queue' => ['app/Support/QueueGate.php'],
]);

it('does not flag name rules for files under tests', function (string $path) {
    expect(RunRiskRules::fromDiff(runDiff([$path => ['x']])))->toBe([]);
})->with([
    'job test' => ['tests/Feature/Jobs/SyncJobTest.php'],
    'auth test' => ['tests/Feature/Auth/LoginTest.php'],
    'migration-like path' => ['tests/database/migrations/x.php'],
]);

it('does not flag concurrency when Job only names a companion job type or action', function (string $path) {
    expect(RunRiskRules::fromDiff(runDiff([$path => ['x']])))->not->toHaveKey(PlanRiskCategory::Concurrency->value);
})->with([
    'enum' => ['app/Enums/CompanionJobType.php'],
    'action' => ['app/Actions/Companion/ExpireCompanionJobsAction.php'],
]);

it('flags concurrency for a lockForUpdate call in the added lines', function () {
    $diff = runDiff(['app/Actions/PayAction.php' => ['$x = Foo::query()->lockForUpdate()->first();']]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::Concurrency->value] ?? [])->toBe(['app/Actions/PayAction.php']);
});

it('does not flag concurrency for lockForUpdate in removed or context lines', function () {
    $diff = "diff --git a/app/Actions/PayAction.php b/app/Actions/PayAction.php\n--- a/app/Actions/PayAction.php\n+++ b/app/Actions/PayAction.php\n@@ -1,2 +1,1 @@\n-\$x->lockForUpdate();\n context lockForUpdate\n";

    expect(RunRiskRules::fromDiff($diff))->not->toHaveKey(PlanRiskCategory::Concurrency->value);
});

it('flags delivery or environment for ci, compose, dockerfile, scripts and manifests', function (string $path) {
    $diff = runDiff([$path => ['x']]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::DeliveryEnvironment->value] ?? [])->toBe([$path]);
})->with([
    'github' => ['.github/workflows/ci.yml'],
    'compose' => ['compose.yaml'],
    'compose prod' => ['compose.prod.yaml'],
    'dockerfile' => ['Dockerfile'],
    'scripts' => ['scripts/deploy.sh'],
    'composer' => ['composer.json'],
    'package' => ['package.json'],
]);

it('flags untested when app changes without any file under tests', function () {
    $diff = runDiff([
        'app/Actions/DoThing.php' => ['x'],
        'app/Models/Thing.php' => ['x'],
    ]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::Untested->value] ?? [])
        ->toBe(['app/Actions/DoThing.php', 'app/Models/Thing.php']);
});

it('does not flag untested when the diff also changes a file under tests', function () {
    $diff = runDiff([
        'app/Actions/DoThing.php' => ['x'],
        'tests/Feature/DoThingTest.php' => ['x'],
    ]);

    expect(RunRiskRules::fromDiff($diff))->not->toHaveKey(PlanRiskCategory::Untested->value);
});

it('does not flag untested when nothing under app changed', function () {
    expect(RunRiskRules::fromDiff(runDiff(['docs/a.md' => ['x']])))->not->toHaveKey(PlanRiskCategory::Untested->value);
});

it('lists every triggering file once per category', function () {
    $diff = runDiff([
        'app/Policies/TaskPolicy.php' => ['x'],
        'app/Http/Middleware/EnsureX.php' => ['x'],
        'tests/Feature/XTest.php' => ['x'],
    ]);

    expect(RunRiskRules::fromDiff($diff)[PlanRiskCategory::Security->value])
        ->toBe(['app/Policies/TaskPolicy.php', 'app/Http/Middleware/EnsureX.php']);
});

it('lets an agent opinion add a category without files but never remove one', function () {
    $diff = runDiff(['database/migrations/2026_01_01_000000_add_x.php' => ['x']]);

    $withOpinion = RunRiskRules::fromDiff($diff, [PlanRiskCategory::Concurrency]);
    $opinionOnly = RunRiskRules::fromDiff(null, [PlanRiskCategory::Security]);

    expect($withOpinion)->toHaveKeys([PlanRiskCategory::Data->value, PlanRiskCategory::Concurrency->value])
        ->and($withOpinion[PlanRiskCategory::Concurrency->value])->toBe([])
        ->and($opinionOnly)->toBe([PlanRiskCategory::Security->value => []])
        ->and(RunRiskRules::fromDiff($diff, [PlanRiskCategory::None]))->toHaveKey(PlanRiskCategory::Data->value);
});

it('keeps the files of a rule category when the opinion repeats it', function () {
    $diff = runDiff(['routes/web.php' => ['x']]);

    expect(RunRiskRules::fromDiff($diff, [PlanRiskCategory::PublicContracts])[PlanRiskCategory::PublicContracts->value])
        ->toBe(['routes/web.php']);
});
