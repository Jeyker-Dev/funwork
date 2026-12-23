<?php

use App\Actions\Companion\CancelAgentRunAction;
use App\Actions\Companion\DecideAgentRunPermissionAction;
use App\Actions\Companion\ExpireAgentRunStateAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Console\Commands\ExpireAgentRunsCommand;
use App\Enums\AgentKind;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\AgentPermissionAlreadyDecidedException;
use App\Exceptions\Companion\AgentPermissionExpiredException;
use App\Exceptions\Companion\AgentRunAlreadyFinishedException;
use App\Exceptions\Companion\InvalidAgentPermissionOptionException;
use App\Models\AgentRun;
use App\Models\AgentRunPermission;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;

it('allows only the run owner to decide a pending permission with a valid option and rejects concurrent double decisions', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create();
    $device = CompanionDevice::factory()->for($owner)->create([
        'last_seen_at' => now(),
        'linked_project_ids' => [$project->id],
        'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
    ]);

    $run = app(StartAgentRunAction::class)($owner, $task, $device, AgentKind::Antigravity);
    $run->update(['status' => AgentRunStatus::AwaitingApproval, 'started_at' => now()]);

    $permission = AgentRunPermission::factory()->for($run)->create([
        'options' => [
            ['optionId' => 'allow', 'name' => 'Allow once', 'kind' => 'allow_once'],
            ['optionId' => 'deny', 'name' => 'Deny', 'kind' => 'reject_once'],
        ],
    ]);

    expect(Gate::forUser($owner)->allows('view', $run))->toBeTrue()
        ->and(Gate::forUser($otherUser)->allows('view', $run))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('decidePermission', $run))->toBeTrue()
        ->and(Gate::forUser($otherUser)->allows('decidePermission', $run))->toBeFalse();

    // Non-owner cannot decide.
    expect(fn () => app(DecideAgentRunPermissionAction::class)($otherUser, $permission, 'allow'))
        ->toThrow(AuthorizationException::class);

    // Invalid optionId rejected.
    expect(fn () => app(DecideAgentRunPermissionAction::class)($owner, $permission, 'allow_always'))
        ->toThrow(InvalidAgentPermissionOptionException::class);

    // First valid decision wins.
    $decided = app(DecideAgentRunPermissionAction::class)($owner, $permission, 'deny');

    expect($decided->status)->toBe(AgentPermissionStatus::Denied)
        ->and($decided->chosen_option_id)->toBe('deny')
        ->and($decided->decided_by)->toBe($owner->id)
        ->and($decided->decided_at->equalTo(now()))->toBeTrue();

    // Second / concurrent decision with stale in-memory Pending model fails cleanly without overwriting.
    expect(fn () => app(DecideAgentRunPermissionAction::class)($owner, $permission, 'allow'))
        ->toThrow(AgentPermissionAlreadyDecidedException::class);

    expect($permission->fresh()->chosen_option_id)->toBe('deny')
        ->and($permission->fresh()->status)->toBe(AgentPermissionStatus::Denied);
});

it('rejects deciding an expired permission and transitions it to Expired', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $run = AgentRun::factory()->for($owner)->awaitingApproval()->create();
    $permission = AgentRunPermission::factory()->for($run)->expired()->create();

    expect(fn () => app(DecideAgentRunPermissionAction::class)($owner, $permission, 'allow'))
        ->toThrow(AgentPermissionExpiredException::class);

    expect($permission->fresh()->status)->toBe(AgentPermissionStatus::Expired);
});

it('allows only the owner to cancel an active run and rejects cancelling terminal runs', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    $activeRun = AgentRun::factory()->for($owner)->running()->create();
    $completedRun = AgentRun::factory()->for($owner)->completed()->create();

    expect(fn () => app(CancelAgentRunAction::class)($otherUser, $activeRun))
        ->toThrow(AuthorizationException::class);

    expect($activeRun->fresh()->cancel_requested_at)->toBeNull();

    $cancelled = app(CancelAgentRunAction::class)($owner, $activeRun);
    expect($cancelled->cancel_requested_at->equalTo(now()))->toBeTrue();

    expect(fn () => app(CancelAgentRunAction::class)($owner, $completedRun))
        ->toThrow(AgentRunAlreadyFinishedException::class);
});

it('expires stale pending permissions and marks active runs of offline devices as failed on schedule', function () {
    $this->freezeSecond();

    $user = User::factory()->create();

    $onlineDevice = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now()->subSeconds(10),
    ]);

    $offlineDevice = CompanionDevice::factory()->for($user)->create([
        'last_seen_at' => now()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS + 2),
    ]);

    $onlineRun = AgentRun::factory()->for($user)->for($onlineDevice)->running()->create();
    $stalePermission = AgentRunPermission::factory()->for($onlineRun)->expired()->create();
    $freshPermission = AgentRunPermission::factory()->for($onlineRun)->create();

    $offlineRun = AgentRun::factory()->for($user)->for($offlineDevice)->awaitingApproval()->create();
    $offlineRunPermission = AgentRunPermission::factory()->for($offlineRun)->create();

    $completedOfflineRun = AgentRun::factory()->for($user)->for($offlineDevice)->completed()->create();

    $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

    expect($stalePermission->fresh()->status)->toBe(AgentPermissionStatus::Expired)
        ->and($freshPermission->fresh()->status)->toBe(AgentPermissionStatus::Pending)
        ->and($onlineRun->fresh()->status)->toBe(AgentRunStatus::Running)
        ->and($offlineRun->fresh()->status)->toBe(AgentRunStatus::Failed)
        ->and($offlineRun->fresh()->finished_at)->not->toBeNull()
        ->and($offlineRunPermission->fresh()->status)->toBe(AgentPermissionStatus::Expired)
        ->and($completedOfflineRun->fresh()->status)->toBe(AgentRunStatus::Completed);

    $scheduledCommands = collect(app(Schedule::class)->events())
        ->map(fn ($event): string => (string) $event->command)
        ->all();

    expect(collect($scheduledCommands)->contains(fn (string $command): bool => str_contains($command, 'companion:expire-runs')))
        ->toBeTrue();
});

describe('ExpireAgentRunStateAction companion jobs', function (): void {
    it('marks a claimed companion job as failed with the timeout reason when its waiting run expires', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $device = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);

        $run = AgentRun::factory()->for($owner)->for($device)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(31),
        ]);

        $job = CompanionJob::factory()->for($device)->for($owner)->claimed()->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $run->id],
        ]);

        app(ExpireAgentRunStateAction::class)();

        $freshRun = $run->fresh();
        $freshJob = $job->fresh();

        expect($freshRun->status)->toBe(AgentRunStatus::ClosedForInactivity)
            ->and($freshRun->stop_reason)->toBe(AgentRun::WAITING_TIMEOUT_STOP_REASON)
            ->and($freshJob->status)->toBe(CompanionJobStatus::Failed)
            ->and($freshJob->result)->toBe(['reason' => AgentRun::WAITING_TIMEOUT_FAILURE_REASON])
            ->and($freshJob->completed_at?->equalTo(now()))->toBeTrue();
    });

    it('marks a claimed companion job as failed with the offline reason when its run fails on an offline device', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $offlineDevice = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS + 5),
        ]);

        $run = AgentRun::factory()->for($owner)->for($offlineDevice)->running()->create();

        $job = CompanionJob::factory()->for($offlineDevice)->for($owner)->claimed()->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $run->id],
        ]);

        app(ExpireAgentRunStateAction::class)();

        $freshRun = $run->fresh();
        $freshJob = $job->fresh();

        expect($freshRun->status)->toBe(AgentRunStatus::Failed)
            ->and($freshRun->failure_reason)->toBe(AgentRun::OFFLINE_FAILURE_REASON)
            ->and($freshJob->status)->toBe(CompanionJobStatus::Failed)
            ->and($freshJob->result)->toBe(['reason' => AgentRun::OFFLINE_FAILURE_REASON])
            ->and($freshJob->completed_at?->equalTo(now()))->toBeTrue();
    });

    it('leaves a claimed companion job untouched when its waiting run has not yet timed out', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $device = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);

        $run = AgentRun::factory()->for($owner)->for($device)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(29),
        ]);

        $job = CompanionJob::factory()->for($device)->for($owner)->claimed()->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $run->id],
        ]);

        app(ExpireAgentRunStateAction::class)();

        $freshJob = $job->fresh();

        expect($run->fresh()->status)->toBe(AgentRunStatus::WaitingForUser)
            ->and($freshJob->status)->toBe(CompanionJobStatus::Claimed)
            ->and($freshJob->result)->toBeNull()
            ->and($freshJob->completed_at)->toBeNull();
    });

    it('leaves a claimed companion job for a different run untouched when another run expires', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $expiredDevice = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);
        $activeDevice = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);

        $expiredRun = AgentRun::factory()->for($owner)->for($expiredDevice)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(31),
        ]);
        $otherRun = AgentRun::factory()->for($owner)->for($activeDevice)->running()->create();

        $expiredJob = CompanionJob::factory()->for($expiredDevice)->for($owner)->claimed()->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $expiredRun->id],
        ]);
        $otherJob = CompanionJob::factory()->for($activeDevice)->for($owner)->claimed()->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $otherRun->id],
        ]);

        app(ExpireAgentRunStateAction::class)();

        expect($expiredJob->fresh()->status)->toBe(CompanionJobStatus::Failed)
            ->and($otherJob->fresh()->status)->toBe(CompanionJobStatus::Claimed)
            ->and($otherJob->fresh()->result)->toBeNull()
            ->and($otherJob->fresh()->completed_at)->toBeNull();
    });

    it('marks a pending companion job as failed when its run is expired', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $offlineDevice = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS + 5),
        ]);

        $run = AgentRun::factory()->for($owner)->for($offlineDevice)->create([
            'status' => AgentRunStatus::Pending,
        ]);

        $job = CompanionJob::factory()->for($offlineDevice)->for($owner)->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $run->id],
            'status' => CompanionJobStatus::Pending,
            'expires_at' => now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS),
        ]);

        app(ExpireAgentRunStateAction::class)();

        $freshJob = $job->fresh();

        expect($run->fresh()->status)->toBe(AgentRunStatus::Failed)
            ->and($freshJob->status)->toBe(CompanionJobStatus::Failed)
            ->and($freshJob->result)->toBe(['reason' => AgentRun::OFFLINE_FAILURE_REASON])
            ->and($freshJob->completed_at?->equalTo(now()))->toBeTrue();
    });

    it('expires runs without error when no companion job exists for those runs', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $onlineDevice = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);
        $offlineDevice = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(CompanionDevice::ONLINE_WINDOW_SECONDS + 5),
        ]);

        $waitingRun = AgentRun::factory()->for($owner)->for($onlineDevice)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(31),
        ]);
        $offlineRun = AgentRun::factory()->for($owner)->for($offlineDevice)->running()->create();

        $summary = app(ExpireAgentRunStateAction::class)();

        expect($summary['timed_out_waiting_runs'])->toBe(1)
            ->and($summary['failed_runs'])->toBe(1)
            ->and($waitingRun->fresh()->status)->toBe(AgentRunStatus::ClosedForInactivity)
            ->and($offlineRun->fresh()->status)->toBe(AgentRunStatus::Failed)
            ->and(CompanionJob::query()->count())->toBe(0);
    });

    it('does not modify a companion job that is already completed when its run expires', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $device = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);

        $run = AgentRun::factory()->for($owner)->for($device)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(31),
        ]);

        $completedAt = now()->subMinutes(10);
        $job = CompanionJob::factory()->for($device)->for($owner)->create([
            'type' => CompanionJobType::AgentRun,
            'payload' => ['agent_run_id' => $run->id],
            'status' => CompanionJobStatus::Completed,
            'result' => ['agent_run_id' => $run->id, 'status' => 'completed'],
            'claimed_at' => now()->subMinutes(32),
            'completed_at' => $completedAt,
        ]);

        app(ExpireAgentRunStateAction::class)();

        $freshJob = $job->fresh();

        expect($run->fresh()->status)->toBe(AgentRunStatus::ClosedForInactivity)
            ->and($freshJob->status)->toBe(CompanionJobStatus::Completed)
            ->and($freshJob->result)->toBe(['agent_run_id' => $run->id, 'status' => 'completed'])
            ->and($freshJob->completed_at?->equalTo($completedAt))->toBeTrue();
    });
});
