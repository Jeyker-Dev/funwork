<?php

use App\Actions\Projects\UpdateInboxItemAction;
use App\Models\InboxItem;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

it('renders inbox component', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('project.inbox', $project))
        ->assertSee('Inbox');
});

it('lists inbox items', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    InboxItem::factory()->count(3)->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
    ]);

    Livewire::actingAs($user)
        ->test('pages::projects.inbox', ['project' => $project])
        ->assertSee($user->inboxItems->first()->content);
});

it('can add an item to inbox', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    Livewire::actingAs($user)
        ->test('pages::projects.inbox', ['project' => $project])
        ->set('form.content', 'New Idea')
        ->call('addItem')
        ->assertHasNoErrors();

    expect($user->inboxItems()->count())->toBe(1);
    expect($user->inboxItems()->first()->project_id)->toBe($project->id);
    expect($user->inboxItems()->first()->content)->toBe('New Idea');
});

it('can delete an item', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $item = InboxItem::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
    ]);

    Livewire::actingAs($user)
        ->test('projects.inbox.delete-item-modal')
        ->call('loadModal', $item->id)
        ->call('delete')
        ->assertHasNoErrors()
        ->assertDispatched('item-deleted');

    expect($user->inboxItems()->count())->toBe(0);
});

it('can edit an own inbox item', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $item = InboxItem::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'content' => 'Original idea',
    ]);

    Livewire::actingAs($user)
        ->test('projects.inbox.edit-item-modal')
        ->call('loadModal', $item->id)
        ->assertSet('form.content', 'Original idea')
        ->set('form.content', 'Updated idea')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show')
        ->assertDispatched('item-updated', id: $item->id);

    expect($item->fresh()->content)->toBe('Updated idea');
});

it('renders the edit button and refreshes inbox items when an item is updated', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $item = InboxItem::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'content' => 'Original idea',
    ]);

    $page = Livewire::actingAs($user)
        ->test('pages::projects.inbox', ['project' => $project])
        ->assertSee("open-edit-item-modal', { id: {$item->id} }", escape: false)
        ->assertSee('Original idea');

    $item->update(['content' => 'Refreshed idea']);

    $page->dispatch('item-updated', id: $item->id)
        ->assertSee('Refreshed idea')
        ->assertDontSee('Original idea');
});

it('forbids another user from editing an inbox item', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $item = InboxItem::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'content' => 'Owner idea',
    ]);

    Livewire::actingAs($otherUser)
        ->test('projects.inbox.edit-item-modal')
        ->call('loadModal', $item->id)
        ->assertForbidden();

    expect(fn () => app(UpdateInboxItemAction::class)($item, 'Tampered idea'))
        ->toThrow(AuthorizationException::class);

    expect($item->fresh()->content)->toBe('Owner idea');
});

it('validates content when editing an inbox item', function (string $invalidContent, string $expectedRule) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $item = InboxItem::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'content' => 'Original idea',
    ]);

    Livewire::actingAs($user)
        ->test('projects.inbox.edit-item-modal')
        ->call('loadModal', $item->id)
        ->set('form.content', $invalidContent)
        ->call('save')
        ->assertHasErrors(['form.content' => $expectedRule]);

    expect($item->fresh()->content)->toBe('Original idea');
})->with([
    'empty' => ['', 'required'],
    'too long' => [str_repeat('a', 1001), 'max'],
]);

it('shows a readable message when the edited idea is empty', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $item = InboxItem::factory()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'content' => 'Original idea',
    ]);

    Livewire::actingAs($user)
        ->test('projects.inbox.edit-item-modal')
        ->call('loadModal', $item->id)
        ->set('form.content', '')
        ->call('save')
        ->assertHasErrors(['form.content' => 'required'])
        ->assertSee('Please write the idea before saving.');
});
