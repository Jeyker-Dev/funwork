<?php

use App\Events\TaskStatusChanged;
use App\Models\Project;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-app-key',
        'broadcasting.connections.reverb.secret' => 'test-app-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app-id',
    ]);

    require base_path('routes/channels.php');
});

function authorizeProjectChannel(User $user, int $projectId): TestResponse
{
    return test()->actingAs($user)->postJson('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-'.TaskStatusChanged::channelName($projectId),
    ]);
}

it('authorizes the project owner to subscribe to the project channel', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);

    authorizeProjectChannel($owner, $project->id)->assertOk();
});

it('refuses a user without access to the project channel', function () {
    $project = Project::factory()->create();
    $stranger = User::factory()->create();

    authorizeProjectChannel($stranger, $project->id)->assertForbidden();
});

it('refuses a subscription to a project that does not exist', function () {
    $user = User::factory()->create();

    authorizeProjectChannel($user, 999_999)->assertForbidden();
});

it('broadcasts the status change on the private project channel', function () {
    $event = new TaskStatusChanged(taskId: 5, projectId: 7, status: 'Done');

    expect($event->broadcastOn())->toHaveCount(1)
        ->and($event->broadcastOn()[0]->name)->toBe('private-project.7')
        ->and($event->broadcastAs())->toBe('task.status.changed');
});
