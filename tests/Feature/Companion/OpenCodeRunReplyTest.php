<?php

use App\Actions\Companion\FetchAgentRunRepliesAction;
use App\Actions\Companion\SendAgentRunReplyAction;
use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Exceptions\Companion\AgentRunModeNotAllowedException;
use App\Exceptions\Companion\AgentRunNotWaitingForUserException;
use App\Http\Requests\AgentRuns\StoreAgentRunReplyRequest;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

describe('OpenCode', function (): void {
    it('stores a reply with mode_id build on a waiting OpenCode run', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => AgentKind::OpenCode,
        ]);

        $reply = app(SendAgentRunReplyAction::class)($run, $owner, 'Execute the plan.', 'build');

        expect($reply)->toBeInstanceOf(AgentRunReply::class)
            ->and($reply->body)->toBe('Execute the plan.')
            ->and($reply->mode_id)->toBe('build')
            ->and($reply->delivered_at)->toBeNull();

        $freshReply = AgentRunReply::query()->findOrFail($reply->id);
        expect($freshReply->mode_id)->toBe('build');
    });

    it('rejects setting a mode on an Antigravity run with AgentRunModeNotAllowedException (422) and stores nothing', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => AgentKind::Antigravity,
        ]);

        try {
            app(SendAgentRunReplyAction::class)($run, $owner, 'Execute the plan.', 'build');
            $this->fail('Expected AgentRunModeNotAllowedException to be thrown.');
        } catch (AgentRunModeNotAllowedException $exception) {
            expect($exception->getMessage())->toBe('This mode cannot be set for this agent run.');

            $jsonRequest = Request::create('/test', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            expect($exception->render($jsonRequest)->getStatusCode())->toBe(422);
        }

        expect(AgentRunReply::query()->count())->toBe(0);
    });

    it('rejects setting a mode on a Codex run with AgentRunModeNotAllowedException (422) and stores nothing', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => AgentKind::Codex,
        ]);

        try {
            app(SendAgentRunReplyAction::class)($run, $owner, 'Execute the plan.', 'build');
            $this->fail('Expected AgentRunModeNotAllowedException to be thrown.');
        } catch (AgentRunModeNotAllowedException $exception) {
            expect($exception->getMessage())->toBe('This mode cannot be set for this agent run.');

            $jsonRequest = Request::create('/test', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
            expect($exception->render($jsonRequest)->getStatusCode())->toBe(422);
        }

        expect(AgentRunReply::query()->count())->toBe(0);
    });

    it('rejects any mode other than build on an OpenCode run via validation or exception and stores nothing', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => AgentKind::OpenCode,
        ]);

        $request = new StoreAgentRunReplyRequest;
        $messages = $request->messages();

        $tooLongValidator = Validator::make(
            ['body' => 'Execute the plan.', 'mode_id' => str_repeat('a', 65)],
            $request->rules(),
            $messages,
        );

        expect($tooLongValidator->fails())->toBeTrue()
            ->and($tooLongValidator->errors()->first('mode_id'))->toBe('The reply mode may not be greater than '.AgentRunReply::MAX_MODE_ID_LENGTH.' characters.');

        $nonStringValidator = Validator::make(
            ['body' => 'Execute the plan.', 'mode_id' => ['build']],
            $request->rules(),
            $messages,
        );

        expect($nonStringValidator->fails())->toBeTrue()
            ->and($nonStringValidator->errors()->first('mode_id'))->toBe($messages['mode_id.string']);

        foreach (['plan', 'gentle-orchestrator', ''] as $disallowedMode) {
            expect(fn () => app(SendAgentRunReplyAction::class)($run, $owner, 'Execute the plan.', $disallowedMode))
                ->toThrow(AgentRunModeNotAllowedException::class);
        }

        expect(AgentRunReply::query()->count())->toBe(0);
    });

    it('rejects a reply with mode on a non-waiting OpenCode run with AgentRunNotWaitingForUserException', function (AgentRunStatus $status): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
            'agent' => AgentKind::OpenCode,
            'status' => $status,
            'started_at' => $status === AgentRunStatus::Pending ? null : now()->subMinute(),
            'finished_at' => $status->isTerminal() ? now() : null,
        ]);

        expect(fn () => app(SendAgentRunReplyAction::class)($run, $owner, 'Execute the plan.', 'build'))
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

    it('includes mode_id in the companion replies payload and returns null for plain replies', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();

        $token = CompanionDevice::generatePlainTextToken();
        $device = CompanionDevice::factory()->for($owner)->withPlainTextToken($token)->create([
            'last_seen_at' => now(),
            'linked_project_ids' => [$project->id],
        ]);

        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => AgentKind::OpenCode,
        ]);

        $plainReply = app(SendAgentRunReplyAction::class)($run, $owner, 'Focus on tests first.');
        $buildReply = app(SendAgentRunReplyAction::class)($run, $owner, 'Execute the plan.', 'build');

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson(route('companion.runs.replies', ['run' => $run->id]))
            ->assertSuccessful();

        expect($response->json('replies'))->toHaveCount(2)
            ->and($response->json('replies.0.id'))->toBe($plainReply->id)
            ->and($response->json('replies.0.body'))->toBe('Focus on tests first.')
            ->and($response->json('replies.0.mode_id'))->toBeNull()
            ->and($response->json('replies.1.id'))->toBe($buildReply->id)
            ->and($response->json('replies.1.body'))->toBe('Execute the plan.')
            ->and($response->json('replies.1.mode_id'))->toBe('build');
    });

    it('keeps Antigravity and Claude Code replies without mode unchanged', function (AgentKind $agent): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => $agent,
        ]);

        $reply = app(SendAgentRunReplyAction::class)($run, $owner, '  Keep going  ');

        expect($reply->body)->toBe('Keep going')
            ->and($reply->mode_id)->toBeNull()
            ->and($run->fresh()->status)->toBe(AgentRunStatus::WaitingForUser);

        $fetched = app(FetchAgentRunRepliesAction::class)($device, $run->id);

        expect($fetched['cancel_requested'])->toBeFalse()
            ->and($fetched['replies'])->toHaveCount(1)
            ->and($fetched['replies'][0]['id'])->toBe($reply->id)
            ->and($fetched['replies'][0]['body'])->toBe('Keep going')
            ->and($fetched['replies'][0]['mode_id'])->toBeNull()
            ->and($run->fresh()->status)->toBe(AgentRunStatus::Running);
    })->with([
        'antigravity' => [AgentKind::Antigravity],
        'claude code' => [AgentKind::ClaudeCode],
        'codex' => [AgentKind::Codex],
    ]);
});
