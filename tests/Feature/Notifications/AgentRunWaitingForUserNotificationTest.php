<?php

use App\Actions\Companion\MarkAgentRunWaitingAction;
use App\Enums\AgentKind;
use App\Models\AgentRun;
use App\Models\CompanionDevice;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AgentRunWaitingForUserNotification;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\WebPush\WebPushChannel;

it('uses only the database channel when the owner has no push subscriptions', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Fix login redirect']);
    $run = AgentRun::factory()->for($owner)->for($project)->for($task)->waitingForUser()->create();

    $notification = new AgentRunWaitingForUserNotification($run);

    expect($notification->via($owner))->toBe(['database']);
});

it('includes WebPushChannel when the owner has an active push subscription', function (): void {
    $owner = User::factory()->create();
    $owner->updatePushSubscription('https://fcm.googleapis.com/fcm/send/sub1', 'key', 'auth');

    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Fix login redirect']);
    $run = AgentRun::factory()->for($owner)->for($project)->for($task)->waitingForUser()->create();

    $notification = new AgentRunWaitingForUserNotification($run);

    expect($notification->via($owner))->toBe(['database', WebPushChannel::class]);
});

it('formats database and web push payloads with title, agent summary, icon, and run link', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Export invoice CSV']);
    $run = AgentRun::factory()->for($owner)->for($project)->for($task)->waitingForUser()->create([
        'agent' => AgentKind::ClaudeCode,
    ]);

    $notification = new AgentRunWaitingForUserNotification($run);
    $expectedUrl = route('show.agent-run', [
        'project' => $project->id,
        'task' => $task->id,
        'run' => $run->id,
    ]);

    $databasePayload = $notification->toDatabase($owner);
    $webPushPayload = $notification->toWebPush($owner, $notification)->toArray();

    expect($databasePayload['type'])->toBe('agent_run_waiting_for_user')
        ->and($databasePayload['title'])->toContain('Export invoice CSV')
        ->and($databasePayload['summary'])->toContain('Claude Code')
        ->and($databasePayload['run_id'])->toBe($run->id)
        ->and($databasePayload['task_id'])->toBe($task->id)
        ->and($databasePayload['project_id'])->toBe($project->id)
        ->and($databasePayload['url'])->toBe($expectedUrl);

    expect($webPushPayload['title'])->toContain('Export invoice CSV')
        ->and($webPushPayload['body'])->toContain('Claude Code')
        ->and($webPushPayload['icon'])->toBe('/apple-touch-icon.png')
        ->and($webPushPayload['data'])->toBe(['url' => $expectedUrl]);
});

it('notifies the run owner only when transitioning into WaitingForUser', function (): void {
    Notification::fake();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->for($owner, 'owner')->create();
    $task = Task::factory()->for($project)->create(['title' => 'Add retry logic']);
    $device = CompanionDevice::factory()->for($owner)->create();

    $run = AgentRun::factory()->for($owner)->for($device)->for($project)->for($task)->running()->create();

    app(MarkAgentRunWaitingAction::class)($device, $run->id);

    Notification::assertSentTo(
        $owner,
        AgentRunWaitingForUserNotification::class,
        fn (AgentRunWaitingForUserNotification $notification): bool => $notification->runId === $run->id,
    );
    Notification::assertNotSentTo($otherUser, AgentRunWaitingForUserNotification::class);

    Notification::fake();

    // Calling waiting again on an already-waiting run does not send a duplicate notification.
    app(MarkAgentRunWaitingAction::class)($device, $run->id);

    Notification::assertNothingSent();
});
