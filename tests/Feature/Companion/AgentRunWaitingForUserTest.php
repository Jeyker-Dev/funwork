<?php

use App\Actions\Companion\CancelAgentRunAction;
use App\Actions\Companion\SendAgentRunReplyAction;
use App\Actions\Companion\StartAgentRunAction;
use App\Console\Commands\ExpireAgentRunsCommand;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Enums\CompanionAgentCli;
use App\Exceptions\Companion\AgentRunNotWaitingForUserException;
use App\Exceptions\Companion\DeviceAlreadyHasActiveRunException;
use App\Http\Requests\AgentRuns\StoreAgentRunReplyRequest;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;

describe('WaitingForUser', function (): void {
    it('includes WaitingForUser in activeCases and blocks starting a new run on a device with a waiting run', function (): void {
        expect(AgentRunStatus::WaitingForUser->value)->toBe('waiting_for_user')
            ->and(AgentRunStatus::WaitingForUser->label())->toBe('Waiting for you')
            ->and(AgentRunStatus::WaitingForUser->isActive())->toBeTrue()
            ->and(in_array(AgentRunStatus::WaitingForUser, AgentRunStatus::activeCases(), true))->toBeTrue();

        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $waitingTask = Task::factory()->for($project)->create();
        $nextTask = Task::factory()->for($project)->create();

        $device = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
            'agents' => [['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20']],
        ]);

        AgentRun::factory()->for($owner)->for($device)->for($project)->for($waitingTask)->waitingForUser()->create();

        expect(fn () => app(StartAgentRunAction::class)($owner, $nextTask, $device, AgentKind::Antigravity))
            ->toThrow(DeviceAlreadyHasActiveRunException::class);
    });

    it('moves an active run to WaitingForUser via the companion waiting endpoint and rejects other devices or finished runs', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();

        $token = CompanionDevice::generatePlainTextToken();
        $device = CompanionDevice::factory()->for($owner)->withPlainTextToken($token)->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
        ]);

        $otherToken = CompanionDevice::generatePlainTextToken();
        CompanionDevice::factory()->for($otherUser)->withPlainTextToken($otherToken)->create([
            'last_seen_at' => now(),
        ]);

        $activeRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();
        $finishedRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->completed()->create();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson(route('companion.runs.waiting', ['run' => $activeRun->id]))
            ->assertSuccessful()
            ->assertJsonPath('run.id', $activeRun->id)
            ->assertJsonPath('run.status', AgentRunStatus::WaitingForUser->value)
            ->assertJsonPath('run.waiting_since', now()->toIso8601String());

        $freshActive = $activeRun->fresh();
        expect($freshActive->status)->toBe(AgentRunStatus::WaitingForUser)
            ->and($freshActive->waiting_since?->equalTo(now()))->toBeTrue();

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->postJson(route('companion.runs.waiting', ['run' => $activeRun->id]))
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson(route('companion.runs.waiting', ['run' => $finishedRun->id]))
            ->assertConflict();

        expect($finishedRun->fresh()->status)->toBe(AgentRunStatus::Completed);
    });

    it('rejects sending a reply to a run that is not WaitingForUser and stores nothing', function (AgentRunStatus $status): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();

        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
            'status' => $status,
            'started_at' => $status === AgentRunStatus::Pending ? null : now()->subMinute(),
            'finished_at' => $status->isTerminal() ? now() : null,
        ]);

        expect(fn () => app(SendAgentRunReplyAction::class)($run, $owner, 'Please continue.'))
            ->toThrow(AgentRunNotWaitingForUserException::class);

        expect(AgentRunReply::query()->count())->toBe(0);
    })->with([
        'pending' => [AgentRunStatus::Pending],
        'running' => [AgentRunStatus::Running],
        'awaiting approval' => [AgentRunStatus::AwaitingApproval],
        'completed' => [AgentRunStatus::Completed],
        'failed' => [AgentRunStatus::Failed],
        'cancelled' => [AgentRunStatus::Cancelled],
        'closed for inactivity' => [AgentRunStatus::ClosedForInactivity],
    ]);

    it('stores an undelivered reply on a WaitingForUser run without changing status and validates in StoreAgentRunReplyRequest', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();

        $reply = app(SendAgentRunReplyAction::class)($run, $owner, '  Clarify the CSV headers  ');

        expect($reply)->toBeInstanceOf(AgentRunReply::class)
            ->and($reply->agent_run_id)->toBe($run->id)
            ->and($reply->user_id)->toBe($owner->id)
            ->and($reply->body)->toBe('Clarify the CSV headers')
            ->and($reply->delivered_at)->toBeNull()
            ->and($run->fresh()->status)->toBe(AgentRunStatus::WaitingForUser);

        $request = new StoreAgentRunReplyRequest;

        $blankValidator = Validator::make(['body' => trim('   ')], $request->rules(), $request->messages());
        expect($blankValidator->fails())->toBeTrue()
            ->and($blankValidator->errors()->first('body'))->toBe($request->messages()['body.required']);

        $tooLongValidator = Validator::make(
            ['body' => str_repeat('a', AgentRunReply::MAX_BODY_LENGTH + 1)],
            $request->rules(),
            $request->messages(),
        );
        expect($tooLongValidator->fails())->toBeTrue()
            ->and($tooLongValidator->errors()->first('body'))->toContain((string) AgentRunReply::MAX_BODY_LENGTH);
    });

    it('forbids a user without view access to the task from sending a reply', function (): void {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();

        expect(fn () => app(SendAgentRunReplyAction::class)($run, $otherUser, 'Sneaky reply'))
            ->toThrow(AuthorizationException::class);

        expect(AgentRunReply::query()->count())->toBe(0);
    });

    it('fetches undelivered replies once, marks them delivered, and moves a WaitingForUser run to Running', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();

        $token = CompanionDevice::generatePlainTextToken();
        $device = CompanionDevice::factory()->for($owner)->withPlainTextToken($token)->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
        ]);

        $otherToken = CompanionDevice::generatePlainTextToken();
        CompanionDevice::factory()->for($otherUser)->withPlainTextToken($otherToken)->create([
            'last_seen_at' => now(),
        ]);

        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();

        $firstReply = AgentRunReply::factory()->for($run)->for($owner)->create([
            'body' => 'First follow-up',
            'delivered_at' => null,
        ]);
        $secondReply = AgentRunReply::factory()->for($run)->for($owner)->create([
            'body' => 'Second follow-up',
            'delivered_at' => null,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->getJson(route('companion.runs.replies', ['run' => $run->id]))
            ->assertNotFound();

        $firstFetch = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson(route('companion.runs.replies', ['run' => $run->id]))
            ->assertSuccessful();

        expect($firstFetch->json('cancel_requested'))->toBeFalse()
            ->and($firstFetch->json('replies'))->toHaveCount(2)
            ->and($firstFetch->json('replies.0.id'))->toBe($firstReply->id)
            ->and($firstFetch->json('replies.0.body'))->toBe('First follow-up')
            ->and($firstFetch->json('replies.1.id'))->toBe($secondReply->id)
            ->and($firstFetch->json('replies.1.body'))->toBe('Second follow-up');

        $freshRun = $run->fresh();
        expect($freshRun->status)->toBe(AgentRunStatus::Running)
            ->and($freshRun->waiting_since)->toBeNull()
            ->and($firstReply->fresh()->delivered_at?->equalTo(now()))->toBeTrue()
            ->and($secondReply->fresh()->delivered_at?->equalTo(now()))->toBeTrue();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson(route('companion.runs.replies', ['run' => $run->id]))
            ->assertSuccessful()
            ->assertExactJson([
                'cancel_requested' => false,
                'replies' => [],
            ]);
    });

    it('closes a waiting run older than 30 minutes as ClosedForInactivity via expiry and keeps a run waiting less than 30 minutes', function (): void {
        $this->freezeSecond();

        expect(config('companion.waiting_timeout_minutes'))->toBe(30)
            ->and(AgentRunStatus::ClosedForInactivity->value)->toBe('closed_for_inactivity')
            ->and(AgentRunStatus::ClosedForInactivity->label())->toBe('Closed for inactivity')
            ->and(AgentRunStatus::ClosedForInactivity->isActive())->toBeFalse()
            ->and(AgentRunStatus::ClosedForInactivity->isTerminal())->toBeTrue()
            ->and(in_array(AgentRunStatus::ClosedForInactivity, AgentRunStatus::activeCases(), true))->toBeFalse();

        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create([
            'last_seen_at' => now()->subSeconds(5),
        ]);

        $expiredWaitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(31),
        ]);
        $freshWaitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'waiting_since' => now()->subMinutes(29),
        ]);

        $this->artisan(ExpireAgentRunsCommand::class)->assertSuccessful();

        $freshExpired = $expiredWaitingRun->fresh();
        $freshRecent = $freshWaitingRun->fresh();

        expect($freshExpired->status)->toBe(AgentRunStatus::ClosedForInactivity)
            ->and($freshExpired->stop_reason)->toBe('waiting_timeout')
            ->and($freshExpired->finished_at?->equalTo(now()))->toBeTrue()
            ->and($freshExpired->waiting_since)->toBeNull()
            ->and($freshRecent->status)->toBe(AgentRunStatus::WaitingForUser)
            ->and($freshRecent->stop_reason)->toBeNull()
            ->and($freshRecent->finished_at)->toBeNull();
    });

    it('allows cancelling a WaitingForUser run', function (): void {
        $this->freezeSecond();

        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();

        $token = CompanionDevice::generatePlainTextToken();
        $device = CompanionDevice::factory()->for($owner)->withPlainTextToken($token)->create([
            'last_seen_at' => now(),
        ]);

        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();

        $cancelled = app(CancelAgentRunAction::class)($owner, $run);

        expect($cancelled->cancel_requested_at?->equalTo(now()))->toBeTrue();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson(route('companion.runs.replies', ['run' => $run->id]))
            ->assertSuccessful()
            ->assertJsonPath('cancel_requested', true);
    });
});
