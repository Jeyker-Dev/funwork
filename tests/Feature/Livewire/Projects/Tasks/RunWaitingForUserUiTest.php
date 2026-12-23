<?php

use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Http\Requests\AgentRuns\StoreAgentRunReplyRequest;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Livewire\Livewire;

describe('WaitingForUser', function (): void {
    it('submits a trimmed reply from the run view, rejects blank or oversized replies with custom messages, and enforces authorization', function (): void {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();
        $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();

        $this->actingAs($otherUser)
            ->get(route('show.agent-run', [$project, $task, $run]))
            ->assertForbidden();

        $request = new StoreAgentRunReplyRequest;
        $messages = $request->messages();

        $component = Livewire::actingAs($owner)
            ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
            ->assertOk();

        $component->set('replyBody', '   ')
            ->call('sendReply')
            ->assertHasErrors(['replyBody'])
            ->assertSee($messages['body.required']);

        expect(AgentRunReply::query()->count())->toBe(0);

        $component->set('replyBody', str_repeat('a', AgentRunReply::MAX_BODY_LENGTH + 1))
            ->call('sendReply')
            ->assertHasErrors(['replyBody'])
            ->assertSee('The reply may not be greater than '.AgentRunReply::MAX_BODY_LENGTH.' characters.');

        expect(AgentRunReply::query()->count())->toBe(0);

        $component->set('replyBody', '  Please add an architecture test too.  ')
            ->call('sendReply')
            ->assertHasNoErrors()
            ->assertSet('replyBody', '');

        $reply = AgentRunReply::query()->first();
        expect($reply)->not->toBeNull()
            ->and($reply->agent_run_id)->toBe($run->id)
            ->and($reply->user_id)->toBe($owner->id)
            ->and($reply->body)->toBe('Please add an architecture test too.')
            ->and($reply->delivered_at)->toBeNull()
            ->and($run->fresh()->status)->toBe(AgentRunStatus::WaitingForUser);

        Livewire::actingAs($otherUser)
            ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
            ->assertForbidden();

        // If project ownership changes after mount, sendReply still enforces view access.
        $project->update(['owner_id' => $otherUser->id]);
        $component->set('replyBody', 'Reply after losing access')
            ->call('sendReply')
            ->assertForbidden();

        expect(AgentRunReply::query()->where('body', 'Reply after losing access')->exists())->toBeFalse();
    });

    it('shows the reply box and Waiting for you chip only when run status is WaitingForUser', function (): void {
        $owner = User::factory()->create();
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
            $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
                'status' => $nonWaitingStatus,
                'started_at' => $nonWaitingStatus === AgentRunStatus::Pending ? null : now()->subMinute(),
                'finished_at' => $nonWaitingStatus->isTerminal() ? now() : null,
            ]);

            Livewire::actingAs($owner)
                ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $run])
                ->assertOk()
                ->assertDontSeeHtml('data-test="sticky-reply-box"')
                ->assertDontSee(AgentRunStatus::WaitingForUser->label());
        }

        $waitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create();

        $waitingComponent = Livewire::actingAs($owner)
            ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $waitingRun])
            ->assertOk()
            ->assertSeeHtml('data-test="sticky-reply-box"')
            ->assertSeeHtml('data-test="send-reply-button"')
            ->assertSee('Reply to the agent')
            ->assertSee(AgentRunStatus::WaitingForUser->label());

        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$waitingComponent->html());
        $xpath = new DOMXPath($dom);
        $replyBox = $xpath->query('//*[@data-test="sticky-reply-box"]')->item(0);

        expect($replyBox)->not->toBeNull()
            ->and($replyBox?->getAttribute('class'))->toContain('sticky')
            ->and($replyBox?->getAttribute('class'))->toContain('bottom-');
    });

    it('shows Waiting for you filter chip, count, label, and orders waiting_for_user right after awaiting_approval on the runs list', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $device = CompanionDevice::factory()->for($owner)->create();

        $makeRun = function (string $title, AgentRunStatus $status, CarbonInterface $createdAt) use ($owner, $project, $device): AgentRun {
            $task = Task::factory()->for($project)->create(['title' => $title]);

            return AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->create([
                'status' => $status,
                'started_at' => $createdAt,
                'waiting_since' => $status === AgentRunStatus::WaitingForUser ? $createdAt : null,
                'finished_at' => $status->isTerminal() ? $createdAt->copy()->addMinute() : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        };

        $makeRun('Approval run', AgentRunStatus::AwaitingApproval, now()->subHours(3));
        $makeRun('Waiting user run', AgentRunStatus::WaitingForUser, now()->subHours(2));
        $makeRun('Running run', AgentRunStatus::Running, now()->subMinutes(10));
        $makeRun('Completed run', AgentRunStatus::Completed, now()->subMinutes(5));

        $component = Livewire::actingAs($owner)
            ->test('pages::projects.runs.index', ['project' => $project])
            ->assertOk()
            ->assertSeeHtml('data-status-chip="'.AgentRunStatus::WaitingForUser->value.'"')
            ->assertSee(AgentRunStatus::WaitingForUser->label())
            ->assertSee('1 waiting for approval · 1 waiting for you · 1 running · 1 completed')
            ->assertSeeInOrder([
                'Approval run',
                'Waiting user run',
                'Running run',
                'Completed run',
            ]);

        $component->call('selectStatus', AgentRunStatus::WaitingForUser->value)
            ->assertSee('Waiting user run')
            ->assertDontSee('Approval run')
            ->assertDontSee('Running run')
            ->assertDontSee('Completed run');
    });

    it('shows the Execute the plan button only for OpenCode runs in WaitingForUser and clicking it stores a build reply', function (): void {
        $owner = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $task = Task::factory()->for($project)->create();
        $device = CompanionDevice::factory()->for($owner)->create();

        foreach ([AgentKind::Antigravity, AgentKind::ClaudeCode, AgentKind::Codex] as $otherAgent) {
            $otherRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
                'agent' => $otherAgent,
            ]);

            Livewire::actingAs($owner)
                ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $otherRun])
                ->assertOk()
                ->assertDontSeeHtml('data-test="execute-plan-button"')
                ->assertDontSee('Execute the plan');
        }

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
                'agent' => AgentKind::OpenCode,
                'status' => $nonWaitingStatus,
                'started_at' => $nonWaitingStatus === AgentRunStatus::Pending ? null : now()->subMinute(),
                'finished_at' => $nonWaitingStatus->isTerminal() ? now() : null,
            ]);

            Livewire::actingAs($owner)
                ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $nonWaitingRun])
                ->assertOk()
                ->assertDontSeeHtml('data-test="execute-plan-button"')
                ->assertDontSee('Execute the plan');
        }

        $openCodeWaitingRun = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->waitingForUser()->create([
            'agent' => AgentKind::OpenCode,
        ]);

        Livewire::actingAs($owner)
            ->test('pages::projects.tasks.runs.show', ['project' => $project, 'task' => $task, 'run' => $openCodeWaitingRun])
            ->assertOk()
            ->assertSeeHtml('data-test="execute-plan-button"')
            ->assertSee('Execute the plan')
            ->call('executePlan')
            ->assertHasNoErrors();

        $reply = AgentRunReply::query()->where('agent_run_id', $openCodeWaitingRun->id)->first();
        expect($reply)->not->toBeNull()
            ->and($reply->body)->toBe('Execute the plan.')
            ->and($reply->mode_id)->toBe('build')
            ->and($reply->user_id)->toBe($owner->id)
            ->and($reply->delivered_at)->toBeNull();
    });

    it('shows the waiting for user runs count on the task board card only when waiting runs exist for the user', function (): void {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = Project::factory()->for($owner, 'owner')->create();
        $waitingTask = Task::factory()->for($project)->create(['title' => 'Needs reply']);
        $runningTask = Task::factory()->for($project)->create(['title' => 'Still running']);
        $device = CompanionDevice::factory()->for($owner)->create();

        AgentRun::factory()->count(2)->for($owner)->for($device)->for($project)->for($waitingTask)->waitingForUser()->create();
        AgentRun::factory()->for($otherUser)->for($device)->for($project)->for($waitingTask)->waitingForUser()->create();
        AgentRun::factory()->for($owner)->for($device)->for($project)->for($runningTask)->running()->create();

        $component = Livewire::actingAs($owner)
            ->test('projects.tasks.task-board', ['project' => $project])
            ->assertOk();

        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$component->html());
        $xpath = new DOMXPath($dom);

        $waitingBadges = $xpath->query('//*[@data-test="task-waiting-runs-count"]');
        expect($waitingBadges->length)->toBe(1)
            ->and(trim((string) $waitingBadges->item(0)?->textContent))->toBe('2');
    });
});
