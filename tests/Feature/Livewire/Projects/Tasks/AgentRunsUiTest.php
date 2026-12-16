<?php

use App\Enums\AgentAuthStatus;
use App\Enums\AgentKind;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\DateHelper;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function makeReadyDevice(User $user, Project $project, array $overrides = []): CompanionDevice
{
    return CompanionDevice::factory()->for($user)->create(array_merge([
        'name' => 'jeyker-laptop',
        'platform' => 'linux',
        'companion_version' => '0.2.0',
        'last_seen_at' => now()->subSeconds(5),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ], $overrides));
}

it('does not show Run with agent in the task panel, while the picker modal filters ready computers strictly, starts a run and redirects', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $otherProject = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Add CSV export',
        'description' => 'Stream rows cleanly.',
    ]);

    $readyDevice = makeReadyDevice($user, $project, ['name' => 'ready-omnibook']);

    // Should NOT appear in ready list:
    makeReadyDevice($user, $project, ['name' => 'offline-box', 'last_seen_at' => now()->subMinutes(5)]);
    makeReadyDevice($user, $otherProject, ['name' => 'other-project-box']);
    makeReadyDevice($user, $project, [
        'name' => 'no-antigravity-box',
        'agents' => [['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1']],
    ]);
    makeReadyDevice($user, $project, ['name' => 'revoked-box', 'revoked_at' => now()]);
    makeReadyDevice($otherUser, $project, ['name' => 'other-user-box']);

    $this->actingAs($user)
        ->get(route('project.tasks', ['project' => $project, 'task' => $task->id]))
        ->assertOk()
        ->assertSeeLivewire('projects.tasks.task-detail-panel')
        ->assertDontSeeHtml('data-test="run-with-agent-button"')
        ->assertDontSeeHtml('aria-label="Run with agent"')
        ->assertDontSeeLivewire('projects.tasks.run-with-agent-modal');

    $modal = Livewire::actingAs($user)
        ->test('projects.tasks.run-with-agent-modal', ['project' => $project, 'task' => $task])
        ->assertSee('ready-omnibook')
        ->assertSee('Project linked · Antigravity 1.5.20')
        ->assertSee('Antigravity')
        ->assertSee('Add CSV export')
        ->assertSee('Stream rows cleanly.')
        ->assertSee('a new keystone/run-… branch')
        ->assertDontSee('offline-box')
        ->assertDontSee('other-project-box')
        ->assertDontSee('no-antigravity-box')
        ->assertDontSee('revoked-box')
        ->assertDontSee('other-user-box')
        ->assertDontSee('Daemon active')
        ->assertDontSee('Autonomous Engine');

    expect(json_encode($modal->snapshot))->not->toContain('kc_')
        ->and(json_encode($modal->snapshot))->not->toContain($readyDevice->token_hash);

    $modal->set('deviceId', $readyDevice->id)
        ->call('startRun')
        ->assertHasNoErrors();

    $run = AgentRun::query()->where('task_id', $task->id)->firstOrFail();

    $modal->assertRedirect(route('show.agent-run', [$project, $task, $run]));

    expect($run->user_id)->toBe($user->id)
        ->and($run->companion_device_id)->toBe($readyDevice->id)
        ->and($run->agent)->toBe(AgentKind::Antigravity)
        ->and($run->status)->toBe(AgentRunStatus::Pending)
        ->and(CompanionJob::query()->where('companion_device_id', $readyDevice->id)->count())->toBe(1);
});

it('shows the link empty state when no device is ready and surfaces StartAgentRunAction errors inline', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    Livewire::actingAs($user)
        ->test('projects.tasks.run-with-agent-modal', ['project' => $project, 'task' => $task])
        ->assertSee('No computer is ready for this project. Link it with:')
        ->assertSee("keystone-companion link {$project->id} /path/to/repo")
        ->assertSee(route('integrations.edit'));

    // Now simulate a device that went offline between render and click.
    $device = makeReadyDevice($user, $project);
    $component = Livewire::actingAs($user)
        ->test('projects.tasks.run-with-agent-modal', ['project' => $project, 'task' => $task])
        ->set('deviceId', $device->id);

    $device->update(['last_seen_at' => now()->subMinutes(5)]);

    $component->call('startRun')
        ->assertHasErrors(['deviceId']);
});

it('shows an empty state in the task panel when the user has no runs for the task', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Fresh task']);
    $otherDevice = makeReadyDevice($otherUser, $project, ['name' => 'other-box']);

    // Run belonging to another user should not be visible or counted.
    AgentRun::factory()->for($otherUser)->for($otherDevice)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-other-user',
    ]);

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertOk()
        ->assertSee('Agent runs')
        ->assertSee('No runs yet. Start one from a confirmed brief in Ask.')
        ->assertDontSee('keystone/run-other-user')
        ->assertDontSee('View all runs');
});

it('lists the 3 newest user runs in the panel with pending pill, view all toggle, and hides other users runs without N+1 queries', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Primary task']);
    $otherTask = Task::factory()->for($project)->create(['title' => 'Other task']);
    $device = makeReadyDevice($user, $project, ['name' => 'MacBook-Pro']);
    $otherDevice = makeReadyDevice($otherUser, $project, ['name' => 'Other-Box']);

    $oldestRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Failed,
        'finished_at' => now()->subDays(2),
        'branch_name' => 'keystone/run-101',
        'created_at' => now()->subDays(2),
    ]);
    $fourthRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-102',
        'created_at' => now()->subDay(),
    ]);
    $thirdRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-103',
        'created_at' => now()->subHours(3),
    ]);
    $secondRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-104',
        'created_at' => now()->subHour(),
    ]);
    $newestRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->awaitingApproval()->create([
        'branch_name' => 'keystone/run-105',
        'created_at' => now()->subMinutes(2),
    ]);

    AgentRunPermission::factory()->for($newestRun)->create([
        'status' => AgentPermissionStatus::Pending,
        'expires_at' => now()->addMinutes(5),
    ]);

    // Expired permission on secondRun should NOT render Needs approval pill.
    AgentRunPermission::factory()->for($secondRun)->expired()->create([
        'status' => AgentPermissionStatus::Pending,
    ]);

    // Unrelated task run and other user's run on same task must not appear.
    AgentRun::factory()->for($user)->for($device)->for($project)->for($otherTask)->completed()->create([
        'branch_name' => 'keystone/run-999',
    ]);
    AgentRun::factory()->for($otherUser)->for($otherDevice)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-888',
    ]);

    $freshProjectForFive = Project::query()->findOrFail($project->id);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $panel = Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $freshProjectForFive, 'taskId' => $task->id])
        ->assertOk()
        ->assertSee('Agent runs')
        ->assertSee('5')
        ->assertSee('Waiting for approval')
        ->assertSee('Needs approval')
        ->assertSee('Antigravity · MacBook-Pro')
        ->assertSee('keystone/run-105')
        ->assertSee('keystone/run-104')
        ->assertSee('keystone/run-103')
        ->assertSee(route('show.agent-run', [$project, $task, $newestRun]))
        ->assertSee(route('show.agent-run', [$project, $task, $secondRun]))
        ->assertSee(route('show.agent-run', [$project, $task, $thirdRun]))
        ->assertDontSee('keystone/run-102')
        ->assertDontSee('keystone/run-101')
        ->assertDontSee('keystone/run-999')
        ->assertDontSee('keystone/run-888')
        ->assertSee('View all runs (5)');

    $queryCountWithFiveRuns = count(DB::getQueryLog());
    DB::disableQueryLog();

    $singleRunTask = Task::factory()->for($project)->create(['title' => 'Single run task']);
    AgentRun::factory()->for($user)->for($device)->for($project)->for($singleRunTask)->completed()->create();
    $freshProjectForOne = Project::query()->findOrFail($project->id);

    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $freshProjectForOne, 'taskId' => $singleRunTask->id])
        ->assertOk();

    $queryCountWithOneRun = count(DB::getQueryLog());
    DB::disableQueryLog();

    $html = $panel->html();
    expect(strpos($html, 'keystone/run-105'))->toBeLessThan(strpos($html, 'keystone/run-104'))
        ->and(strpos($html, 'keystone/run-104'))->toBeLessThan(strpos($html, 'keystone/run-103'))
        ->and(substr_count($html, 'Needs approval'))->toBe(1)
        ->and($queryCountWithFiveRuns)->toBe($queryCountWithOneRun);

    // Expanding in place reveals older runs and hides the View all runs button.
    $panel->call('expandRuns')
        ->assertSee('keystone/run-102')
        ->assertSee('keystone/run-101')
        ->assertSee(route('show.agent-run', [$project, $task, $fourthRun]))
        ->assertSee(route('show.agent-run', [$project, $task, $oldestRun]))
        ->assertDontSee('View all runs');
});

it('does not show View all runs when there are 3 or fewer runs', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    AgentRun::factory()->count(3)->for($user)->for($device)->for($project)->for($task)->completed()->create();

    Livewire::actingAs($user)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertOk()
        ->assertSee('3')
        ->assertDontSee('View all runs');
});

it('links back to the task panel deep link from the agent run page breadcrumb', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Linked back task']);
    $device = makeReadyDevice($user, $project);
    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $expectedBackUrl = route('project.tasks', ['project' => $project, 'task' => $task->id]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('href="'.$expectedBackUrl.'"')
        ->assertDontSeeHtml('href="'.route('show.task', [$project, $task]).'"');
});

it('enforces owner authorization (403) and scoped task bindings (404) on the run page', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $taskA = Task::factory()->for($project)->create();
    $taskB = Task::factory()->for($project)->create();
    $device = makeReadyDevice($owner, $project);

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($taskA)->running()->create();

    $this->actingAs($owner)
        ->get(route('show.agent-run', [$project, $taskA, $run]))
        ->assertOk();

    $this->actingAs($otherUser)
        ->get(route('show.agent-run', [$project, $taskA, $run]))
        ->assertForbidden();

    $this->actingAs($owner)
        ->get(route('show.agent-run', [$project, $taskB, $run]))
        ->assertNotFound();
});

it('joins message chunks as escaped plain text, collapses thoughts, merges tool call updates, and keeps session info in cards', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Add CSV export']);
    $device = makeReadyDevice($user, $project, ['name' => 'thinkpad-workstation']);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create([
        'branch_name' => 'keystone/run-12',
    ]);

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'session_info',
        'payload' => ['title' => 'Exporting tasks CSV'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'thought',
        'payload' => ['text' => 'First thought '],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 3,
        'type' => 'thought',
        'payload' => ['text' => 'second thought'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 4,
        'type' => 'message',
        'payload' => ['text' => 'Hello '],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 5,
        'type' => 'message',
        'payload' => ['text' => '<script>alert("xss")</script> world'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 6,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'tc-1',
            'kind' => 'edit',
            'title' => 'Edit exporter',
            'status' => 'in_progress',
            'locations' => [['path' => 'app/Actions/ExportCsv.php']],
        ],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 7,
        'type' => 'tool_call_update',
        'payload' => [
            'toolCallId' => 'tc-1',
            'kind' => 'edit',
            'title' => 'Edit exporter',
            'status' => 'completed',
        ],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 8,
        'type' => 'usage',
        'payload' => ['usage' => ['input_tokens' => 1200, 'output_tokens' => 300]],
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('Add CSV export')
        ->assertSee('Exporting tasks CSV')
        ->assertSee('thinkpad-workstation')
        ->assertSee('keystone/run-12')
        ->assertSee('Thinking')
        ->assertSee('Hello <script>alert("xss")</script> world')
        ->assertDontSeeHtml('<script>alert("xss")</script>')
        ->assertSee('Edit exporter')
        ->assertSee('app/Actions/ExportCsv.php')
        ->assertSee('Completed')
        ->assertSee('1,500')
        ->assertDontSee('Applied clean patch without conflicts');

    expect(substr_count($component->html(), 'data-tool-call-id="tc-1"'))->toBe(1)
        ->and(substr_count($component->html(), 'data-thought-group="1"'))->toBe(1)
        ->and(json_encode($component->snapshot))->not->toContain('kc_')
        ->and(json_encode($component->snapshot))->not->toContain($device->token_hash);
});

it('approves, denies, displays expired permissions, and rejects deciding another run permission', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->awaitingApproval()->create();
    $otherRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->awaitingApproval()->create();

    $pendingAllow = AgentRunPermission::factory()->for($run)->create([
        'title' => 'php artisan test --compact',
        'status' => AgentPermissionStatus::Pending,
        'expires_at' => now()->addSeconds(180),
    ]);

    $otherRunPermission = AgentRunPermission::factory()->for($otherRun)->create([
        'title' => 'rm -rf /tmp/something',
        'status' => AgentPermissionStatus::Pending,
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('Waiting for approval')
        ->assertSee('amber')
        ->assertSee('php artisan test --compact')
        ->assertSee("Runs on your computer inside the run's worktree.");

    $component->call('approvePermission', $pendingAllow->id)
        ->assertHasNoErrors();

    expect($pendingAllow->fresh()->status)->toBe(AgentPermissionStatus::Allowed)
        ->and($pendingAllow->fresh()->chosen_option_id)->toBe('allow')
        ->and($run->fresh()->status)->toBe(AgentRunStatus::Running);

    $component->assertSee('Allowed');

    // Deny flow
    $run->update(['status' => AgentRunStatus::AwaitingApproval]);
    $pendingDeny = AgentRunPermission::factory()->for($run)->create([
        'acp_request_id' => 'req-deny-1',
        'title' => 'git status',
        'status' => AgentPermissionStatus::Pending,
    ]);

    $component->call('denyPermission', $pendingDeny->id)
        ->assertHasNoErrors();

    expect($pendingDeny->fresh()->status)->toBe(AgentPermissionStatus::Denied)
        ->and($pendingDeny->fresh()->chosen_option_id)->toBe('deny');

    $component->assertSee('Denied');

    // Expired permission renders as Expired
    AgentRunPermission::factory()->for($run)->create([
        'acp_request_id' => 'req-exp-1',
        'title' => 'php artisan migrate',
        'status' => AgentPermissionStatus::Expired,
    ]);

    $component->call('$refresh')->assertSee('Expired');

    // Deciding another run's permission fails
    expect(fn () => $component->call('approvePermission', $otherRunPermission->id))
        ->toThrow(ModelNotFoundException::class);

    expect($otherRunPermission->fresh()->status)->toBe(AgentPermissionStatus::Pending);
});

it('cancels active runs only for the owner and polls only while active', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();

    $component = Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSeeHtml('wire:poll.2s')
        ->assertSee('Cancel run')
        ->call('cancelRun')
        ->assertHasNoErrors();

    expect($run->fresh()->cancel_requested_at)->not->toBeNull();

    // Terminal run stops polling and hides Cancel run.
    $run->update([
        'status' => AgentRunStatus::Completed,
        'stop_reason' => 'end_turn',
        'finished_at' => now(),
    ]);

    $component->call('$refresh')
        ->assertDontSeeHtml('wire:poll')
        ->assertDontSee('Cancel run');

    $component->call('cancelRun')->assertHasErrors(['run']);
});

it('renders colored diff lines, changes file list, and truncated note on the diff tab', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $diffSample = <<<'DIFF'
diff --git a/app/Actions/ExportCsv.php b/app/Actions/ExportCsv.php
index 1111111..2222222 100644
--- a/app/Actions/ExportCsv.php
+++ b/app/Actions/ExportCsv.php
@@ -1,3 +1,4 @@
 <?php
-// old line
+// new line
DIFF;

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-77',
        'diff_stat' => ['files' => 1, 'insertions' => 1, 'deletions' => 1],
        'diff' => $diffSample."\n".str_repeat('+', AgentRun::MAX_DIFF_BYTES),
    ]);
    // Trim exactly to cap like FinishAgentRunAction
    $run->update(['diff' => substr($run->diff, 0, AgentRun::MAX_DIFF_BYTES)]);

    $component = Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('app/Actions/ExportCsv.php')
        ->assertSee('git checkout keystone/run-77')
        ->set('tab', 'diff')
        ->assertSee('+// new line')
        ->assertSee('-// old line')
        ->assertSee('truncated');

    $failedRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Failed,
        'failure_reason' => 'Antigravity binary exited unexpectedly.',
        'finished_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $failedRun])
        ->assertSee('Failure reason')
        ->assertSee('Antigravity binary exited unexpectedly.')
        ->assertDontSeeHtml('wire:poll');
});

it('shows the final run token usage even when later ACP usage events only report context size', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Completed,
        'usage' => ['inputTokens' => 21773, 'outputTokens' => 1052, 'totalTokens' => 52791],
    ]);

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'usage',
        'payload' => ['size' => 1048576, 'used' => 0],
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('52,791');
});

it('shows worktree file paths relative to the run and strips local file links from agent messages', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create();
    $worktreeFile = "/home/someone/.local/share/keystone-companion/worktrees/run-{$run->id}/app/Notes.php";

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'call_1',
            'kind' => 'edit',
            'status' => 'completed',
            'title' => 'File Notes.php',
            'locations' => [['path' => $worktreeFile]],
        ],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'message',
        'payload' => ['text' => "Created [Notes.php](file://{$worktreeFile}) with the class."],
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSee('app/Notes.php')
        ->assertSee('Created Notes.php with the class.')
        ->assertDontSee('/home/someone/')
        ->assertDontSee('file://');
});

it('shows exact fixed duration in the header for finished and cancelled runs', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $startedAt = now()->subSeconds(55);
    $finishedAt = now();

    $completedRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Completed,
        'stop_reason' => 'end_turn',
        'started_at' => $startedAt,
        'finished_at' => $finishedAt,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $completedRun])
        ->assertSee('Ran for 0:55')
        ->assertSeeHtml('data-test="run-fixed-duration"')
        ->assertDontSeeHtml('data-test="run-live-timer"')
        ->assertSee('Run initiated at '.$startedAt->format('H:i:s \U\T\C'));

    $cancelledStart = now()->subSeconds(125);
    $cancelledRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Cancelled,
        'started_at' => $cancelledStart,
        'finished_at' => $finishedAt,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $cancelledRun])
        ->assertSee('Ran for 2:05')
        ->assertSeeHtml('data-test="run-fixed-duration"')
        ->assertDontSeeHtml('data-test="run-live-timer"');
});

it('shows a live elapsed timer for active started runs and a clear queued label when not started', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project);

    $startedAt = now()->subSeconds(12);
    $activeRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->running()->create([
        'started_at' => $startedAt,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $activeRun])
        ->assertSeeHtml('data-test="run-live-timer"')
        ->assertSeeHtml('startedAtMs: '.$startedAt->getTimestampMs())
        ->assertSeeHtml('setInterval')
        ->assertSee('Running for')
        ->assertSee('0:12')
        ->assertDontSeeHtml('data-test="run-fixed-duration"')
        ->assertDontSee('Ran for')
        ->assertSee('Run initiated at '.$startedAt->format('H:i:s \U\T\C'));

    $queuedRun = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Pending,
        'started_at' => null,
        'finished_at' => null,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $queuedRun])
        ->assertSeeHtml('data-test="run-queued-time"')
        ->assertSee('Queued')
        ->assertSee('Not started yet')
        ->assertDontSeeHtml('data-test="run-live-timer"')
        ->assertDontSeeHtml('data-test="run-fixed-duration"')
        ->assertDontSee('Ran for');
});

it('formats run durations via DateHelper::formatDuration across boundary values', function (int $seconds, string $expected) {
    expect(DateHelper::formatDuration($seconds))->toBe($expected);
})->with([
    '0 s' => [0, '0:00'],
    '59 s' => [59, '0:59'],
    '60 s' => [60, '1:00'],
    '3599 s' => [3599, '59:59'],
    '3600 s' => [3600, '1:00:00'],
]);

it('lists Codex and OpenCode in the run picker, filters ready devices by selected agent, and starts a Codex run', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $antigravityDevice = makeReadyDevice($user, $project, ['name' => 'agy-box']);
    $codexDevice = makeReadyDevice($user, $project, [
        'name' => 'codex-box',
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4'],
        ],
    ]);

    $modal = Livewire::actingAs($user)
        ->test('projects.tasks.run-with-agent-modal', ['project' => $project, 'task' => $task])
        ->assertOk()
        ->assertSeeHtml('value="'.AgentKind::Antigravity->value.'"')
        ->assertSeeHtml('value="'.AgentKind::OpenCode->value.'"')
        ->assertSeeHtml('value="'.AgentKind::Codex->value.'"')
        ->assertSee(AgentKind::OpenCode->label())
        ->assertSee(AgentKind::Codex->label())
        ->assertSee('agy-box')
        ->assertDontSee('codex-box');

    $modal->set('agent', AgentKind::Codex->value)
        ->assertSee('codex-box')
        ->assertDontSee('agy-box')
        ->assertSee('Project linked · Codex 0.177.4')
        ->set('deviceId', $codexDevice->id)
        ->call('startRun')
        ->assertHasNoErrors();

    $run = AgentRun::query()->where('task_id', $task->id)->firstOrFail();

    expect($run->agent)->toBe(AgentKind::Codex)
        ->and($run->companion_device_id)->toBe($codexDevice->id)
        ->and($run->status)->toBe(AgentRunStatus::Pending);
});

it('auto-selects Codex in the run picker when only Codex is ready on a computer', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $codexDevice = makeReadyDevice($user, $project, [
        'name' => 'codex-only-box',
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4'],
        ],
    ]);

    Livewire::actingAs($user)
        ->test('projects.tasks.run-with-agent-modal', ['project' => $project, 'task' => $task])
        ->assertOk()
        ->assertSet('agent', AgentKind::Codex->value)
        ->assertSet('deviceId', $codexDevice->id)
        ->assertSee('codex-only-box')
        ->assertSee('Project linked · Codex 0.177.4');
});

it('shows Not signed in and the blocked reason in the run modal and disables starting a run for a signed_out agent', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $device = makeReadyDevice($user, $project, [
        'name' => 'signed-out-codex-box',
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_out'],
        ],
    ]);

    $component = Livewire::actingAs($user)
        ->test('projects.tasks.run-with-agent-modal', ['project' => $project, 'task' => $task])
        ->assertOk()
        ->assertSet('agent', AgentKind::Codex->value)
        ->assertSet('deviceId', $device->id)
        ->assertSee('Not signed in')
        ->assertSee(AgentAuthStatus::SignedOut->blockedReason('Codex'));

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);
    $startButton = $xpath->query('//button[@data-test="start-agent-run-button"]')->item(0);

    expect($startButton?->hasAttribute('disabled'))->toBeTrue();

    $component->call('startRun')
        ->assertHasErrors(['deviceId']);

    expect(AgentRun::query()->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(0);
});

it('displays Codex as the agent label on the run view', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = makeReadyDevice($user, $project, [
        'name' => 'codex-box',
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4'],
        ],
    ]);

    $run = AgentRun::factory()->for($user)->for($device)->for($project)->for($task)->awaitingApproval()->create([
        'agent' => AgentKind::Codex,
        'branch_name' => 'keystone/run-55',
    ]);

    AgentRunPermission::factory()->for($run)->create([
        'title' => 'php artisan test',
        'status' => AgentPermissionStatus::Pending,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('Codex')
        ->assertSee('Codex wants to run a command')
        ->assertSee('This will ask your companion to stop Codex on branch keystone/run-55.');
});
