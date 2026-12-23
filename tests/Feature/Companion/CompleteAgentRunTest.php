<?php

use App\Actions\Companion\CompleteAgentRunAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentKind;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\AgentRunNotWaitingForUserException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

it('completes a waiting run, expires pending permissions, and frees the device for a new run', function (): void {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $nextTask = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
        'usage' => ['input_tokens' => 500, 'output_tokens' => 150],
        'diff_stat' => ['files_changed' => 1, 'insertions' => 10, 'deletions' => 2],
    ]);

    $pendingPermission = AgentRunPermission::factory()->for($run)->create([
        'status' => AgentPermissionStatus::Pending,
    ]);
    $allowedPermission = AgentRunPermission::factory()->for($run)->create([
        'acp_request_id' => 'req-allowed',
        'status' => AgentPermissionStatus::Allowed,
        'chosen_option_id' => 'allow',
        'decided_by' => $owner->id,
        'decided_at' => now()->subMinute(),
    ]);

    $completed = app(CompleteAgentRunAction::class)($owner, $run);

    expect($completed->status)->toBe(AgentRunStatus::Completed)
        ->and($completed->stop_reason)->toBe(AgentRun::USER_FINISHED_STOP_REASON)
        ->and($completed->waiting_since)->toBeNull()
        ->and($completed->finished_at?->equalTo(now()))->toBeTrue()
        ->and($completed->usage)->toBe(['input_tokens' => 500, 'output_tokens' => 150])
        ->and($completed->diff_stat)->toBe(['files_changed' => 1, 'insertions' => 10, 'deletions' => 2])
        ->and($pendingPermission->fresh()->status)->toBe(AgentPermissionStatus::Expired)
        ->and($allowedPermission->fresh()->status)->toBe(AgentPermissionStatus::Allowed);

    $nextRun = app(StartAgentRunAction::class)($owner, $nextTask, $device, AgentKind::Antigravity);
    expect($nextRun->status)->toBe(AgentRunStatus::Pending);
});

it('forbids non-owners from finishing a waiting run', function (): void {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $run = AgentRun::factory()->for($owner)->waitingForUser()->create();

    expect(Gate::forUser($owner)->allows('finish', $run))->toBeTrue()
        ->and(Gate::forUser($otherUser)->allows('finish', $run))->toBeFalse();

    expect(fn () => app(CompleteAgentRunAction::class)($otherUser, $run))
        ->toThrow(AuthorizationException::class);

    expect($run->fresh()->status)->toBe(AgentRunStatus::WaitingForUser);
});

it('rejects finishing terminal runs with AgentRunAlreadyFinishedException', function (AgentRunStatus $status): void {
    $owner = User::factory()->create();
    $run = AgentRun::factory()->for($owner)->create([
        'status' => $status,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinute(),
    ]);

    expect(fn () => app(CompleteAgentRunAction::class)($owner, $run))
        ->toThrow(AgentRunAlreadyFinishedException::class);

    expect($run->fresh()->status)->toBe($status);
})->with([
    'completed' => [AgentRunStatus::Completed],
    'failed' => [AgentRunStatus::Failed],
    'cancelled' => [AgentRunStatus::Cancelled],
    'closed for inactivity' => [AgentRunStatus::ClosedForInactivity],
]);

it('rejects finishing active runs that are not waiting for user with AgentRunNotWaitingForUserException', function (AgentRunStatus $status): void {
    $owner = User::factory()->create();
    $run = AgentRun::factory()->for($owner)->create([
        'status' => $status,
        'started_at' => $status === AgentRunStatus::Pending ? null : now()->subMinute(),
    ]);

    expect(fn () => app(CompleteAgentRunAction::class)($owner, $run))
        ->toThrow(AgentRunNotWaitingForUserException::class);

    expect($run->fresh()->status)->toBe($status);
})->with([
    'pending' => [AgentRunStatus::Pending],
    'running' => [AgentRunStatus::Running],
    'awaiting approval' => [AgentRunStatus::AwaitingApproval],
]);

it('shows the Finish run button only when waiting for user and finishes the run from the UI', function (): void {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    foreach ([
        AgentRunStatus::Pending,
        AgentRunStatus::Running,
        AgentRunStatus::AwaitingApproval,
        AgentRunStatus::Completed,
        AgentRunStatus::Failed,
        AgentRunStatus::Cancelled,
        AgentRunStatus::ClosedForInactivity,
    ] as $nonWaitingStatus) {
        $nonWaitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
            'status' => $nonWaitingStatus,
            'started_at' => $nonWaitingStatus === AgentRunStatus::Pending ? null : now()->subMinute(),
            'finished_at' => $nonWaitingStatus->isTerminal() ? now() : null,
        ]);

        Livewire::actingAs($owner)
            ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $nonWaitingRun])
            ->assertOk()
            ->assertDontSeeHtml('data-test="finish-run-button"')
            ->assertDontSee('Finish run');
    }

    $waitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();
    $pendingPermission = AgentRunPermission::factory()->for($waitingRun)->create([
        'status' => AgentPermissionStatus::Pending,
    ]);

    Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $waitingRun])
        ->assertOk()
        ->assertSeeHtml('data-test="finish-run-button"')
        ->assertSee('Finish run')
        ->call('finishRun')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="finish-run-button"')
        ->assertDontSeeHtml('data-test="sticky-reply-box"')
        ->assertSee(AgentRunStatus::Completed->label());

    $freshRun = $waitingRun->fresh();
    expect($freshRun->status)->toBe(AgentRunStatus::Completed)
        ->and($freshRun->stop_reason)->toBe(AgentRun::USER_FINISHED_STOP_REASON)
        ->and($freshRun->waiting_since)->toBeNull()
        ->and($freshRun->finished_at?->equalTo(now()))->toBeTrue()
        ->and($pendingPermission->fresh()->status)->toBe(AgentPermissionStatus::Expired);

    $anotherWaitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();
    $component = Livewire::actingAs($owner)
        ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $anotherWaitingRun])
        ->assertOk();

    $anotherWaitingRun->update(['user_id' => $otherUser->id]);
    $component->call('finishRun')->assertForbidden();

    expect($anotherWaitingRun->fresh()->status)->toBe(AgentRunStatus::WaitingForUser);
});

it('sets cancel_requested_at when completing a waiting run so the companion replies endpoint returns cancel_requested true', function (): void {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $token = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()->for($owner)->withPlainTextToken($token)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
    ]);

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
        'cancel_requested_at' => null,
    ]);

    $completed = app(CompleteAgentRunAction::class)($owner, $run);

    expect($completed->cancel_requested_at)->not->toBeNull()
        ->and($completed->cancel_requested_at?->equalTo(now()))->toBeTrue();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson(route('companion.runs.replies', ['run' => $run->id]))
        ->assertSuccessful()
        ->assertJsonPath('cancel_requested', true);
});
