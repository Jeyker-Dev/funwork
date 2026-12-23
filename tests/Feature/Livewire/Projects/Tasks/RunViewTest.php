<?php

use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Livewire\Livewire;

it('renders pending approval cards inside a sticky container while a permission is pending', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->awaitingApproval()->create();
    $permission = AgentRunPermission::factory()->for($run)->create([
        'title' => 'php artisan test --compact',
        'status' => AgentPermissionStatus::Pending,
        'expires_at' => now()->addMinutes(3),
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk();

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);

    $stickyContainer = $xpath->query('//*[@data-test="sticky-pending-approvals"]')->item(0);

    expect($stickyContainer)->not->toBeNull()
        ->and($stickyContainer?->getAttribute('class'))->toContain('sticky')
        ->and($stickyContainer?->getAttribute('class'))->toContain('bottom-')
        ->and($xpath->query('.//*[@data-test="allow-permission-'.$permission->id.'"]', $stickyContainer)->length)->toBe(1)
        ->and($xpath->query('.//*[@data-test="deny-permission-'.$permission->id.'"]', $stickyContainer)->length)->toBe(1);

    // Without pending permissions, the sticky container is not rendered.
    $permission->update(['status' => AgentPermissionStatus::Allowed]);
    $run->update(['status' => AgentRunStatus::Running]);

    $component->call('$refresh')
        ->assertDontSeeHtml('data-test="sticky-pending-approvals"');
});

it('collapses resolved commands into one expandable line instead of separate rows', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'cmd-1',
            'kind' => 'execute',
            'title' => 'git status -sb',
            'status' => 'completed',
        ],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'cmd-2',
            'kind' => 'execute',
            'title' => 'php artisan test',
            'status' => 'completed',
        ],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 3,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'cmd-3',
            'kind' => 'execute',
            'title' => 'composer lint',
            'status' => 'in_progress',
        ],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 4,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'edit-1',
            'kind' => 'edit',
            'title' => 'Edit exporter',
            'status' => 'completed',
            'locations' => [['path' => 'app/Actions/ExportCsv.php']],
        ],
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('2 commands ✓')
        ->assertSee('composer lint')
        ->assertSee('Edit exporter')
        ->assertDontSeeHtml('data-tool-call-id="cmd-1"')
        ->assertDontSeeHtml('data-tool-call-id="cmd-2"')
        ->assertSeeHtml('data-tool-call-id="cmd-3"')
        ->assertSeeHtml('data-tool-call-id="edit-1"');

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);

    $details = $xpath->query('//details[@data-test="resolved-commands"]');
    expect($details->length)->toBe(1)
        ->and($details->item(0)?->hasAttribute('open'))->toBeFalse()
        ->and($details->item(0)?->textContent)->toContain('git status -sb')
        ->and($details->item(0)?->textContent)->toContain('php artisan test');

    // When any resolved command failed, omit the checkmark from the summary label.
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 5,
        'type' => 'tool_call',
        'payload' => [
            'toolCallId' => 'cmd-4',
            'kind' => 'execute',
            'title' => 'php artisan test --filter=BrokenTest',
            'status' => 'failed',
        ],
    ]);

    $failedSummaryHtml = $component->call('$refresh')->html();
    $failedDom = new DOMDocument;
    @$failedDom->loadHTML('<?xml encoding="UTF-8">'.$failedSummaryHtml);
    $failedXpath = new DOMXPath($failedDom);
    $summaryText = trim(preg_replace('/\s+/', ' ', $failedXpath->query('//details[@data-test="resolved-commands"]/summary')->item(0)?->textContent ?? ''));

    expect($summaryText)->toBe('3 commands');
});

it('matches the collapsed resolved commands count with the project runs list commands count', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Unified count task']);
    $device = CompanionDevice::factory()->for($owner)->create();

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-1', 'kind' => 'execute', 'title' => 'git status', 'status' => 'in_progress'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'tool_call_update',
        'payload' => ['toolCallId' => 'cmd-1', 'kind' => 'execute', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 3,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-2', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 4,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-3', 'title' => 'vendor/bin/pint --test', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 5,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'edit-1', 'kind' => 'edit', 'title' => 'Edit file', 'status' => 'completed'],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('3 commands');

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('3 commands ✓');
});

it('renders the follow toggle with aria-pressed true by default and aria-controls pointing to the feed container', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk();

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);

    $toggle = $xpath->query('//button[@data-test="follow-latest-toggle"]')->item(0);
    $controlsId = $toggle?->getAttribute('aria-controls') ?? '';

    expect($toggle)->not->toBeNull()
        ->and($toggle?->getAttribute('aria-pressed'))->toBe('true')
        ->and($controlsId)->not->toBe('')
        ->and($xpath->query('//*[@id="'.$controlsId.'"]')->length)->toBe(1);
});

it('toggles the follow toggle aria-pressed to false when paused', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->call('toggleFollowLatest')
        ->assertSee('Paused');

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);

    $toggle = $xpath->query('//button[@data-test="follow-latest-toggle"]')->item(0);
    expect($toggle?->getAttribute('aria-pressed'))->toBe('false');
});

it('allows and denies permissions from the sticky approval card', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->awaitingApproval()->create();

    $allowPermission = AgentRunPermission::factory()->for($run)->create([
        'acp_request_id' => 'req-sticky-allow',
        'title' => 'php artisan test --compact',
        'status' => AgentPermissionStatus::Pending,
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertSeeHtml('data-test="sticky-pending-approvals"')
        ->call('approvePermission', $allowPermission->id)
        ->assertHasNoErrors();

    expect($allowPermission->fresh()->status)->toBe(AgentPermissionStatus::Allowed)
        ->and($run->fresh()->status)->toBe(AgentRunStatus::Running);

    $run->update(['status' => AgentRunStatus::AwaitingApproval]);
    $denyPermission = AgentRunPermission::factory()->for($run)->create([
        'acp_request_id' => 'req-sticky-deny',
        'title' => 'rm -rf build',
        'status' => AgentPermissionStatus::Pending,
    ]);

    $component->call('$refresh')
        ->assertSeeHtml('data-test="sticky-pending-approvals"')
        ->call('denyPermission', $denyPermission->id)
        ->assertHasNoErrors();

    expect($denyPermission->fresh()->status)->toBe(AgentPermissionStatus::Denied);
});

it('uses Waiting for approval as the unified label for AwaitingApproval across enum, list, and run view', function (): void {
    expect(AgentRunStatus::AwaitingApproval->label())->toBe('Waiting for approval');

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->awaitingApproval()->create();

    AgentRunPermission::factory()->for($run)->create([
        'title' => 'php artisan test',
        'status' => AgentPermissionStatus::Pending,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.runs.index', ['project' => $project])
        ->assertOk()
        ->assertSee('Waiting for approval')
        ->assertDontSee('Awaiting approval');

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('Waiting for approval')
        ->assertDontSee('Awaiting approval');
});

it('shows no resolved commands line on the run view when no commands are reported', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'message',
        'payload' => ['text' => 'Updated notes only.'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'edit-1', 'kind' => 'edit', 'title' => 'Edit notes', 'status' => 'completed'],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('Updated notes only.')
        ->assertDontSeeHtml('data-test="resolved-commands"')
        ->assertDontSee('0 commands')
        ->assertDontSee('0 command');
});

it('groups repeated resolved commands with a repeat count while keeping total command count in the summary', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

    foreach (range(1, 3) as $seq) {
        AgentRunEvent::factory()->for($run)->create([
            'sequence' => $seq,
            'type' => 'tool_call',
            'payload' => ['toolCallId' => 'cmd-'.$seq, 'kind' => 'execute', 'title' => 'git status -sb', 'status' => 'completed'],
        ]);
    }
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 4,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-4', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 5,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-5', 'kind' => 'execute', 'title' => 'git status -sb', 'status' => 'failed'],
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('5 commands');

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);

    $rows = $xpath->query('//details[@data-test="resolved-commands"]//li');
    expect($rows->length)->toBe(3);

    $repeatBadge = $xpath->query('.//*[@data-test="resolved-command-repeat-count"]', $rows->item(0));
    expect($repeatBadge->length)->toBe(1)
        ->and(trim((string) $repeatBadge->item(0)?->textContent))->toBe('×3');

    $singleBadge = $xpath->query('.//*[@data-test="resolved-command-repeat-count"]', $rows->item(1));
    expect($singleBadge->length)->toBe(0);
});

it('renders a Show more toggle only for long agent messages', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();
    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 1,
        'type' => 'message',
        'payload' => ['text' => 'Short summary.'],
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSee('Short summary.')
        ->assertDontSeeHtml('data-test="toggle-long-message"');

    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 2,
        'type' => 'tool_call',
        'payload' => ['toolCallId' => 'cmd-sep', 'kind' => 'execute', 'title' => 'php artisan test', 'status' => 'completed'],
    ]);
    AgentRunEvent::factory()->for($run)->create([
        'sequence' => 3,
        'type' => 'message',
        'payload' => ['text' => str_repeat("Log line output from test runner.\n", 20)],
    ]);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
        ->assertOk()
        ->assertSeeHtml('data-test="toggle-long-message"')
        ->assertSee('Show more');

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
    $xpath = new DOMXPath($dom);

    expect($xpath->query('//*[@data-test="toggle-long-message"]')->length)->toBe(1);
});
