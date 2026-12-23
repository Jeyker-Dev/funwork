<?php

use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Livewire\Livewire;

it('allows the project owner to view the runs page and forbids another user', function (): void {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $this->get(route('project.runs', $project))
        ->assertRedirect(route('login'));

    $this->actingAs($otherUser)
        ->get(route('project.runs', $project))
        ->assertForbidden();

    $this->actingAs($owner)
        ->get(route('project.runs', $project))
        ->assertSuccessful()
        ->assertSee('Runs')
        ->assertSee('To start a run, discuss the task in Ask first.')
        ->assertSee(route('project.ask', $project));
});

it('lists only runs belonging to the current project and links each row to show.agent-run', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $otherProject = Project::factory()->for($owner, 'owner')->create();

    $task = Task::factory()->for($project)->create(['title' => 'Current project task']);
    $otherTask = Task::factory()->for($otherProject)->create(['title' => 'Other project task']);
    $device = CompanionDevice::factory()->for($owner)->create();

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create([
        'branch_name' => 'keystone/run-current',
    ]);

    AgentRun::factory()->for($owner)->for($device)->for($otherProject)->for($otherTask)->completed()->create([
        'branch_name' => 'keystone/run-other',
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('Current project task')
        ->assertSee('keystone/run-current')
        ->assertSee(route('show.agent-run', ['project' => $project, 'task' => $task, 'run' => $run]))
        ->assertDontSee('Other project task')
        ->assertDontSee('keystone/run-other');
});

it('displays a status count summary containing only statuses that exist in the project', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->awaitingApproval()->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();
    AgentRun::factory()->count(2)->for($owner)->for($device)->for($project)->for($task)->completed()->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
        'status' => AgentRunStatus::Failed,
        'started_at' => now()->subMinutes(2),
        'finished_at' => now(),
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('1 waiting for approval · 1 running · 2 completed · 1 failed')
        ->assertSee(AgentRunStatus::WaitingForUser->label())
        ->assertDontSee('waiting for you');

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);
    $countLine = trim(preg_replace('/\s+/', ' ', $xpath->query('//*[@data-test="runs-count-summary"]')->item(0)?->textContent ?? ''));

    expect($countLine)->toBe('1 waiting for approval · 1 running · 2 completed · 1 failed');
});

it('filters runs by status chip and shows all runs when All is selected', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $approvalTask = Task::factory()->for($project)->create(['title' => 'Run awaiting approval']);
    $runningTask = Task::factory()->for($project)->create(['title' => 'Run currently running']);
    $completedTask = Task::factory()->for($project)->create(['title' => 'Run completed']);
    $failedTask = Task::factory()->for($project)->create(['title' => 'Run failed']);
    $cancelledTask = Task::factory()->for($project)->create(['title' => 'Run cancelled']);
    $pendingTask = Task::factory()->for($project)->create(['title' => 'Run pending']);

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($approvalTask)->awaitingApproval()->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($runningTask)->running()->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($completedTask)->completed()->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($failedTask)->create([
        'status' => AgentRunStatus::Failed,
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($cancelledTask)->create([
        'status' => AgentRunStatus::Cancelled,
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($pendingTask)->create([
        'status' => AgentRunStatus::Pending,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('Run awaiting approval')
        ->assertSee('Run currently running')
        ->assertSee('Run completed')
        ->assertSee('Run failed')
        ->assertSee('Run cancelled')
        ->assertSee('Run pending')
        ->assertSee('Pending')
        ->assertSee(AgentRunStatus::WaitingForUser->label())
        ->assertDontSeeHtml('data-status-chip="pending"');

    $component->call('selectStatus', AgentRunStatus::AwaitingApproval->value)
        ->assertSee('Run awaiting approval')
        ->assertDontSee('Run currently running')
        ->assertDontSee('Run completed')
        ->assertDontSee('Run failed')
        ->assertDontSee('Run cancelled')
        ->assertDontSee('Run pending');

    $component->call('selectStatus', AgentRunStatus::Running->value)
        ->assertSee('Run currently running')
        ->assertDontSee('Run awaiting approval')
        ->assertDontSee('Run completed');

    $component->call('selectStatus', AgentRunStatus::Completed->value)
        ->assertSee('Run completed')
        ->assertDontSee('Run awaiting approval')
        ->assertDontSee('Run currently running');

    $component->call('selectStatus', AgentRunStatus::Failed->value)
        ->assertSee('Run failed')
        ->assertDontSee('Run completed');

    $component->call('selectStatus', AgentRunStatus::Cancelled->value)
        ->assertSee('Run cancelled')
        ->assertDontSee('Run failed');

    $component->call('selectStatus', '')
        ->assertSee('Run awaiting approval')
        ->assertSee('Run currently running')
        ->assertSee('Run completed')
        ->assertSee('Run failed')
        ->assertSee('Run cancelled')
        ->assertSee('Run pending');
});

it('filters runs by the selected agent and populates agent options from project runs', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $antigravityTask = Task::factory()->for($project)->create(['title' => 'Antigravity task']);
    $claudeTask = Task::factory()->for($project)->create(['title' => 'Claude Code task']);
    $codexTask = Task::factory()->for($project)->create(['title' => 'Codex task']);

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($antigravityTask)->completed()->create([
        'agent' => AgentKind::Antigravity,
    ]);
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($claudeTask)->completed()->create([
        'agent' => AgentKind::ClaudeCode,
    ]);
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($codexTask)->completed()->create([
        'agent' => AgentKind::Codex,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('All agents')
        ->assertSeeHtml('value="'.AgentKind::Antigravity->value.'"')
        ->assertSeeHtml('value="'.AgentKind::ClaudeCode->value.'"')
        ->assertSeeHtml('value="'.AgentKind::Codex->value.'"')
        ->assertSee('Antigravity task')
        ->assertSee('Claude Code task')
        ->assertSee('Codex task');

    $component->set('agentFilter', AgentKind::ClaudeCode->value)
        ->assertSee('Claude Code task')
        ->assertDontSee('Antigravity task')
        ->assertDontSee('Codex task');

    $component->set('agentFilter', AgentKind::Codex->value)
        ->assertSee('Codex task')
        ->assertDontSee('Antigravity task')
        ->assertDontSee('Claude Code task');

    $component->set('agentFilter', AgentKind::Antigravity->value)
        ->assertSee('Antigravity task')
        ->assertDontSee('Claude Code task')
        ->assertDontSee('Codex task');

    $component->set('agentFilter', '')
        ->assertSee('Antigravity task')
        ->assertSee('Claude Code task')
        ->assertSee('Codex task');
});

it('omits command and file counts when not reported instead of inventing numbers', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $unreportedTask = Task::factory()->for($project)->create(['title' => 'Unreported metrics run']);
    $reportedTask = Task::factory()->for($project)->create(['title' => 'Reported metrics run']);

    $unreportedRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($unreportedTask)->running()->create([
        'diff_stat' => null,
    ]);
    // An edit event is not a command, so unreportedRun still has zero reported commands.
    AgentRunEvent::factory()->for($unreportedRun)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'edit-1', 'kind' => 'edit', 'title' => 'Edit file'],
    ]);

    $reportedRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($reportedTask)->completed()->create([
        'diff_stat' => ['files_changed' => 3, 'insertions' => 12, 'deletions' => 4],
    ]);
    AgentRunEvent::factory()->for($reportedRun)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-1', 'kind' => 'execute', 'title' => 'git status'],
    ]);
    AgentRunEvent::factory()->for($reportedRun)->create([
        'sequence' => 2,
        'type' => 'tool_call_update',
        'payload' => ['toolCallId' => 'cmd-1', 'kind' => 'execute', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($reportedRun)->create([
        'sequence' => 3,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-2', 'kind' => 'execute', 'title' => 'php artisan test'],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('Unreported metrics run')
        ->assertDontSee('0 commands')
        ->assertDontSee('0 files changed');

    $reportedHtml = Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->set('statusFilter', AgentRunStatus::Completed->value)
        ->assertSee('2 commands')
        ->assertSee('3 files changed')
        ->html();

    expect($reportedHtml)->toContain('2 commands')
        ->and($reportedHtml)->toContain('3 files changed');

    $unreportedHtml = Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->set('statusFilter', AgentRunStatus::Running->value)
        ->assertSee('Unreported metrics run')
        ->html();

    expect($unreportedHtml)->not->toContain('command')
        ->and($unreportedHtml)->not->toContain('file changed')
        ->and($unreportedHtml)->not->toContain('files changed');
});

it('shows finished duration for completed runs and elapsed duration for running runs', function (): void {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $finishedTask = Task::factory()->for($project)->create(['title' => 'Finished run']);
    $runningTask = Task::factory()->for($project)->create(['title' => 'Running run']);

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($finishedTask)->create([
        'status' => AgentRunStatus::Completed,
        'started_at' => now()->subMinutes(10),
        'finished_at' => now()->subMinutes(10)->addSeconds(134),
    ]);

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($runningTask)->running()->create([
        'started_at' => now()->subSeconds(48),
        'finished_at' => null,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('2:14')
        ->assertDontSee('10:00')
        ->assertSee('0:48');
});

it('orders awaiting_approval runs first, then running runs, then the rest newest first', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $makeRun = function (string $title, AgentRunStatus $status, CarbonInterface $createdAt) use ($owner, $project, $device): void {
        $task = Task::factory()->for($project)->create(['title' => $title]);

        AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
            'status' => $status,
            'started_at' => $createdAt,
            'finished_at' => $status->isTerminal() ? $createdAt->copy()->addMinute() : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    };

    $makeRun('Older completed run', AgentRunStatus::Completed, now()->subHours(5));
    $makeRun('Older approval run', AgentRunStatus::AwaitingApproval, now()->subHours(4));
    $makeRun('Older running run', AgentRunStatus::Running, now()->subHours(3));
    $makeRun('Newer completed run', AgentRunStatus::Completed, now()->subHour());
    $makeRun('Newer running run', AgentRunStatus::Running, now()->subMinutes(30));
    $makeRun('Newer approval run', AgentRunStatus::AwaitingApproval, now()->subMinutes(10));
    $makeRun('Newest failed run', AgentRunStatus::Failed, now()->subMinutes(5));

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSeeInOrder([
            'Newer approval run',
            'Older approval run',
            'Newer running run',
            'Older running run',
            'Newest failed run',
            'Newer completed run',
            'Older completed run',
        ]);
});

it('shows empty state when project has no runs and no-results state when filters match nothing', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('No runs yet')
        ->assertSee('Runs start from a task. Discuss a task in Ask, then start a run with the brief you confirm.')
        ->assertSee('Go to Tasks')
        ->assertSee(route('project.tasks', $project))
        ->assertDontSee('No runs match this filter.');

    $task = Task::factory()->for($project)->create(['title' => 'Completed run task']);
    $device = CompanionDevice::factory()->for($owner)->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertDontSee('No runs yet')
        ->call('selectStatus', AgentRunStatus::Failed->value)
        ->assertSee('No runs match this filter.')
        ->assertSee('Clear filters')
        ->call('clearFilters')
        ->assertSee('Completed run task')
        ->assertDontSee('No runs match this filter.');
});

it('shows Runs in the project sidebar right after Ask and marks it active', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();

    $response = $this->actingAs($owner)
        ->get(route('project.runs', $project))
        ->assertSuccessful();

    $dom = new DOMDocument;
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);

    $sidebarItems = $xpath->query('//a[@data-flux-sidebar-item]');
    $labels = [];
    foreach ($sidebarItems as $item) {
        $labels[] = trim(preg_replace('/\s+/', ' ', $item->textContent));
    }

    $askIndex = array_search('Ask', $labels, true);
    $runsIndex = array_search('Runs', $labels, true);

    expect($askIndex)->not->toBeFalse()
        ->and($runsIndex)->toBe($askIndex + 1);

    $activeRuns = $xpath->query('//a[@data-flux-sidebar-item and @data-current and contains(., "Runs")]');
    expect($activeRuns->length)->toBe(1)
        ->and($activeRuns->item(0)?->getAttribute('href'))->toBe(route('project.runs', $project));
});

it('adds aria-controls to the run detail view tabs pointing to their panels', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk();

    $dom = new DOMDocument;
    @$dom->loadHTML($component->html());
    $xpath = new DOMXPath($dom);

    $activityTab = $xpath->query('//button[@data-test="tab-activity"]')->item(0);
    $diffTab = $xpath->query('//button[@data-test="tab-diff"]')->item(0);

    $activityControls = $activityTab?->getAttribute('aria-controls') ?? '';
    $diffControls = $diffTab?->getAttribute('aria-controls') ?? '';

    expect($activityControls)->not->toBe('')
        ->and($diffControls)->not->toBe('')
        ->and($diffControls)->not->toBe($activityControls)
        ->and($xpath->query('//*[@id="'.$activityControls.'"]')->length)->toBe(1);

    $diffHtml = $component->call('setTab', 'diff')->html();
    $diffDom = new DOMDocument;
    @$diffDom->loadHTML($diffHtml);
    $diffXpath = new DOMXPath($diffDom);

    expect($diffXpath->query('//*[@id="'.$diffControls.'"]')->length)->toBe(1);
});

it('shows closed for inactivity runs in the summary count and filters them by chip', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $inactiveTask = Task::factory()->for($project)->create(['title' => 'Timed out run']);
    $completedTask = Task::factory()->for($project)->create(['title' => 'Finished run']);

    AgentRun::factory()->for($owner)->for($device)->for($project)->for($inactiveTask)->create([
        'status' => AgentRunStatus::ClosedForInactivity,
        'stop_reason' => AgentRun::WAITING_TIMEOUT_STOP_REASON,
        'started_at' => now()->subMinutes(40),
        'finished_at' => now()->subMinutes(10),
    ]);
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($completedTask)->completed()->create();

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSeeHtml('data-status-chip="'.AgentRunStatus::ClosedForInactivity->value.'"')
        ->assertSee(AgentRunStatus::ClosedForInactivity->label())
        ->assertSee('1 completed · 1 closed for inactivity')
        ->call('selectStatus', AgentRunStatus::ClosedForInactivity->value)
        ->assertSee('Timed out run')
        ->assertDontSee('Finished run');
});

it('shows the waiting for user runs count badge on the Runs sidebar item', function (): void {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $otherProject = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $otherTask = Task::factory()->for($otherProject)->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    AgentRun::factory()->count(2)->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();
    AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();
    AgentRun::factory()->for($otherUser)->for($device)->for($project)->for($task)->waitingForUser()->create();
    AgentRun::factory()->for($owner)->for($device)->for($otherProject)->for($otherTask)->waitingForUser()->create();

    $response = $this->actingAs($owner)
        ->get(route('project.runs', $project))
        ->assertSuccessful();

    $dom = new DOMDocument;
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);

    $badge = $xpath->query('//a[@data-flux-sidebar-item and contains(., "Runs")]//*[@data-flux-navlist-badge]')->item(0);
    expect($badge)->not->toBeNull()
        ->and(trim((string) $badge?->textContent))->toBe('2');
});
