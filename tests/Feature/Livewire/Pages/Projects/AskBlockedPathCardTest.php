<?php

use App\Enums\AgentPermissionStatus;
use Livewire\Livewire;

it('shows the blocked path on a command that names it and still lets the command be allowed', function () {
    [$owner, $project, $conversation, $permission] = pendingAskPermissionWithFolder(
        '/home/jeyker-dev/Work/funwork',
        'cat .env',
    );
    $permission->update(['blocked_path' => '.env']);

    $component = Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertSeeHtml('data-test="ask-permission-blocked-path-'.$permission->id.'"')
        ->assertSee('Touches a blocked path: .env')
        ->assertSeeHtml('data-test="allow-ask-permission-'.$permission->id.'"');

    $component->call('approvePermission', $permission->id)->assertHasNoErrors();

    expect($permission->fresh()->status)->toBe(AgentPermissionStatus::Allowed);
});

it('does not show the blocked path row when the command names no blocked path', function () {
    [$owner, $project, $conversation, $permission] = pendingAskPermissionWithFolder(
        '/home/jeyker-dev/Work/funwork',
        'find . -name "*.php"',
    );

    Livewire::actingAs($owner)
        ->test('pages::projects.ask', ['project' => $project, 'conversation' => $conversation])
        ->assertDontSeeHtml('data-test="ask-permission-blocked-path-'.$permission->id.'"');
});
