<?php

use App\Actions\Companion\StartAgentRunAction;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\AiMessageRole;
use App\Enums\AiMessageStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Enums\TaskStepStatus;
use App\Exceptions\Companion\CompanionAgentMissingException;
use App\Exceptions\Companion\CompanionAgentSignedOutException;
use App\Exceptions\Companion\CompanionDeviceOfflineException;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Exceptions\Companion\DeviceAlreadyHasActiveRunException;
use App\Exceptions\Companion\ProjectNotLinkedToDeviceException;
use App\Exceptions\RunBriefs\RunBriefNotConfirmedException;
use App\Exceptions\RunBriefs\RunBriefTaskMismatchException;
use App\Models\AgentRun;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\RunBrief;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

it('stores only accessible linked_project_ids on heartbeat and silently drops inaccessible ids', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownedProjectA = Project::factory()->for($user, 'owner')->create();
    $ownedProjectB = Project::factory()->for($user, 'owner')->create();
    $otherProject = Project::factory()->for($otherUser, 'owner')->create();

    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.2.0',
            'agents' => [
                ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
            ],
            'linked_project_ids' => [
                $ownedProjectA->id,
                $otherProject->id,
                999999,
                $ownedProjectB->id,
                $ownedProjectA->id,
            ],
        ])
        ->assertSuccessful()
        ->assertJsonStructure(['heartbeat_interval', 'jobs']);

    expect($device->fresh()->linked_project_ids)->toBe([
        $ownedProjectA->id,
        $ownedProjectB->id,
    ]);
});

it('rejects paths or non-integer values in linked_project_ids on heartbeat', function (array $linkedProjects) {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    CompanionDevice::factory()->for($user)->withPlainTextToken($plainToken)->create();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.2.0',
            'agents' => [],
            'linked_project_ids' => $linkedProjects,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('linked_project_ids.0');
})->with([
    'local path string' => [['/Users/jeyker/code/funwork']],
    'associative object with path' => [[['id' => 1, 'path' => '/tmp/repo']]],
    'zero id' => [[0]],
]);

it('keeps F1 heartbeat without linked_project_ids and Ping jobs working unchanged', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create(['linked_project_ids' => [10]]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.1.0',
            'agents' => [],
        ])
        ->assertSuccessful();

    expect($device->fresh()->linked_project_ids)->toBe([10]);
});

it('starts an agent run and creates an AgentRun job holding only agent_run_id in its payload', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Implement search filter',
        'description' => 'Filter tasks by status and priority.',
    ]);

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);

    expect($run)->toBeInstanceOf(AgentRun::class)
        ->and($run->user_id)->toBe($user->id)
        ->and($run->companion_device_id)->toBe($device->id)
        ->and($run->project_id)->toBe($project->id)
        ->and($run->task_id)->toBe($task->id)
        ->and($run->agent)->toBe(AgentKind::Antigravity)
        ->and($run->status)->toBe(AgentRunStatus::Pending)
        ->and($run->branch_name)->toBe(AgentRun::BRANCH_PREFIX.$run->id);

    $job = CompanionJob::query()->where('companion_device_id', $device->id)->first();

    expect($job)->not->toBeNull()
        ->and($job->user_id)->toBe($user->id)
        ->and($job->type)->toBe(CompanionJobType::AgentRun)
        ->and($job->status)->toBe(CompanionJobStatus::Pending)
        ->and($job->payload)->toBe(['agent_run_id' => $run->id])
        ->and($job->expires_at->equalTo(now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS)))->toBeTrue();
});

it('rejects starting an agent run when the device is offline, revoked, unlinked, missing Antigravity, owned by another user, or busy', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $otherDevice = CompanionDevice::factory()->for($otherUser)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($owner, $task, $otherDevice, AgentKind::Antigravity))
        ->toThrow(AuthorizationException::class);

    $revokedDevice = CompanionDevice::factory()->for($owner)->revoked()->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($owner, $task, $revokedDevice, AgentKind::Antigravity))
        ->toThrow(CompanionDeviceRevokedException::class);

    $offlineDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS + 5),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($owner, $task, $offlineDevice, AgentKind::Antigravity))
        ->toThrow(CompanionDeviceOfflineException::class);

    $unlinkedDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($owner, $task, $unlinkedDevice, AgentKind::Antigravity))
        ->toThrow(ProjectNotLinkedToDeviceException::class);

    $missingAgentDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.0.0']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($owner, $task, $missingAgentDevice, AgentKind::Antigravity))
        ->toThrow(CompanionAgentMissingException::class);

    $busyDevice = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    app(StartAgentRunAction::class)($owner, $task, $busyDevice, AgentKind::Antigravity);

    expect(fn () => app(StartAgentRunAction::class)($owner, $task, $busyDevice, AgentKind::Antigravity))
        ->toThrow(DeviceAlreadyHasActiveRunException::class);

    $otherProject = Project::factory()->for($otherUser, 'owner')->create();
    $otherTask = Task::factory()->for($otherProject)->create();

    expect(fn () => app(StartAgentRunAction::class)($owner, $otherTask, $busyDevice, AgentKind::Antigravity))
        ->toThrow(AuthorizationException::class);

    expect(AgentRun::query()->count())->toBe(1);

    // Once the active run finishes, a new run can be started on the same device.
    AgentRun::query()->first()->update([
        'status' => AgentRunStatus::Completed,
        'finished_at' => now(),
    ]);

    $secondRun = app(StartAgentRunAction::class)($owner, $task, $busyDevice, AgentKind::Antigravity);
    expect($secondRun->id)->not->toBeNull()
        ->and(AgentRun::query()->count())->toBe(2);
});

it('stores agent_runs.brief with content, citations, criteria, and steps when starting from a confirmed RunBrief', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create([
        'title' => 'Implement brief launch',
        'description' => "- [ ] Snapshot brief\n- [ ] Use snapshot prompt",
    ]);
    TaskStep::factory()->for($task)->create([
        'title' => 'Update StartAgentRunAction',
        'position' => 0,
        'status' => TaskStepStatus::Pending,
    ]);
    TaskStep::factory()->for($task)->create([
        'title' => 'Update formattedPrompt',
        'position' => 1,
        'status' => TaskStepStatus::Done,
    ]);

    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $message = AiMessage::factory()->create([
        'ai_conversation_id' => $conversation->id,
        'role' => AiMessageRole::Assistant,
        'status' => AiMessageStatus::Completed,
    ]);

    $confirmedBrief = RunBrief::factory()->confirmed()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Implement brief snapshot inside StartAgentRunAction transaction.',
        'sources' => [$message->id],
    ]);

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $run = app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity, $confirmedBrief);

    expect($run->brief)->toMatchArray([
        'run_brief_id' => $confirmedBrief->id,
        'ai_conversation_id' => $conversation->id,
        'content' => 'Implement brief snapshot inside StartAgentRunAction transaction.',
        'sources' => [$message->id],
        'acceptance_criteria' => "- [ ] Snapshot brief\n- [ ] Use snapshot prompt",
        'steps' => [
            ['title' => 'Update StartAgentRunAction', 'position' => 0, 'status' => 'pending'],
            ['title' => 'Update formattedPrompt', 'position' => 1, 'status' => 'done'],
        ],
    ]);
});

it('rejects starting an AgentRun from a draft RunBrief with RunBriefNotConfirmedException', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $draftBrief = RunBrief::factory()->draft()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Draft only.',
    ]);

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity, $draftBrief))
        ->toThrow(RunBriefNotConfirmedException::class);

    expect(AgentRun::query()->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(0);
});

it('rejects starting an AgentRun from a RunBrief of another task with RunBriefTaskMismatchException', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $taskA = Task::factory()->for($project)->create();
    $taskB = Task::factory()->for($project)->create();
    $conversationB = AiConversation::factory()->forTask($taskB)->create(['user_id' => $user->id]);
    $briefB = RunBrief::factory()->confirmed()->create([
        'ai_conversation_id' => $conversationB->id,
        'task_id' => $taskB->id,
        'content' => 'Brief for task B.',
    ]);

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($user, $taskA, $device, AgentKind::Antigravity, $briefB))
        ->toThrow(RunBriefTaskMismatchException::class);

    expect(AgentRun::query()->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(0);
});

it('stores no AgentRun and no RunBrief snapshot when the device is busy', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $conversation = AiConversation::factory()->forTask($task)->create(['user_id' => $user->id]);
    $confirmedBrief = RunBrief::factory()->confirmed()->create([
        'ai_conversation_id' => $conversation->id,
        'task_id' => $task->id,
        'content' => 'Should roll back on busy device.',
    ]);

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    // Start an initial run without a brief so the device is busy.
    app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity);

    expect(fn () => app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Antigravity, $confirmedBrief))
        ->toThrow(DeviceAlreadyHasActiveRunException::class);

    expect(AgentRun::query()->count())->toBe(1)
        ->and(AgentRun::query()->whereNotNull('brief')->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(1);
});

it('forbids another user from starting an AgentRun from someone else\'s RunBrief', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    $ownerProject = Project::factory()->for($owner, 'owner')->create();
    $ownerTask = Task::factory()->for($ownerProject)->create();
    $ownerConversation = AiConversation::factory()->forTask($ownerTask)->create(['user_id' => $owner->id]);
    $ownerBrief = RunBrief::factory()->confirmed()->create([
        'ai_conversation_id' => $ownerConversation->id,
        'task_id' => $ownerTask->id,
        'content' => 'Private confirmed brief.',
    ]);

    $otherProject = Project::factory()->for($otherUser, 'owner')->create();
    $otherTask = Task::factory()->for($otherProject)->create();
    $otherDevice = CompanionDevice::factory()->for($otherUser)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$otherProject->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($otherUser, $otherTask, $otherDevice, AgentKind::Antigravity, $ownerBrief))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(StartAgentRunAction::class)($otherUser, $ownerTask, $otherDevice, AgentKind::Antigravity, $ownerBrief))
        ->toThrow(AuthorizationException::class);

    expect(AgentRun::query()->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(0);
});

it('starts an OpenCode run when the device detected opencode and rejects with CompanionAgentMissingException when missing', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $deviceWithoutOpenCode = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($user, $task, $deviceWithoutOpenCode, AgentKind::OpenCode))
        ->toThrow(CompanionAgentMissingException::class);

    expect(AgentRun::query()->count())->toBe(0);

    $deviceWithOpenCode = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::OpenCode->value, 'version' => '1.19.6'],
        ],
    ]);

    $run = app(StartAgentRunAction::class)($user, $task, $deviceWithOpenCode, AgentKind::OpenCode);

    expect($run)->toBeInstanceOf(AgentRun::class)
        ->and($run->agent)->toBe(AgentKind::OpenCode)
        ->and($run->status)->toBe(AgentRunStatus::Pending);
});

it('starts a Codex run when the device detected codex and rejects with CompanionAgentMissingException when missing', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $deviceWithoutCodex = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($user, $task, $deviceWithoutCodex, AgentKind::Codex))
        ->toThrow(CompanionAgentMissingException::class);

    expect(AgentRun::query()->count())->toBe(0);

    $deviceWithCodex = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4'],
        ],
    ]);

    $run = app(StartAgentRunAction::class)($user, $task, $deviceWithCodex, AgentKind::Codex);

    expect($run)->toBeInstanceOf(AgentRun::class)
        ->and($run->agent)->toBe(AgentKind::Codex)
        ->and($run->status)->toBe(AgentRunStatus::Pending);
});

it('refuses starting a run for a signed_out agent with CompanionAgentSignedOutException and creates no run or job', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $device = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_out'],
        ],
    ]);

    expect(fn () => app(StartAgentRunAction::class)($user, $task, $device, AgentKind::Codex))
        ->toThrow(CompanionAgentSignedOutException::class);

    expect(AgentRun::query()->count())->toBe(0)
        ->and(CompanionJob::query()->count())->toBe(0);
});

it('allows starting a run when auth_status is omitted (unknown) for OpenCode and Antigravity', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user, 'owner')->create();
    $task = Task::factory()->for($project)->create();

    $openCodeDevice = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::OpenCode->value, 'version' => '1.19.6'],
        ],
    ]);

    $openCodeRun = app(StartAgentRunAction::class)($user, $task, $openCodeDevice, AgentKind::OpenCode);

    expect($openCodeRun->agent)->toBe(AgentKind::OpenCode)
        ->and($openCodeRun->status)->toBe(AgentRunStatus::Pending);

    $antigravityDevice = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
        ],
    ]);

    $antigravityRun = app(StartAgentRunAction::class)($user, $task, $antigravityDevice, AgentKind::Antigravity);

    expect($antigravityRun->agent)->toBe(AgentKind::Antigravity)
        ->and($antigravityRun->status)->toBe(AgentRunStatus::Pending);
});
