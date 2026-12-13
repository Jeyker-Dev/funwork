<?php

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

it('allows the task owner to view, update, and delete a step while denying another user', function (): void {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $step = TaskStep::factory()->for($task)->create();

    expect($owner->can('view', $step))->toBeTrue()
        ->and($owner->can('update', $step))->toBeTrue()
        ->and($owner->can('delete', $step))->toBeTrue();

    expect($otherUser->can('view', $step))->toBeFalse()
        ->and($otherUser->can('update', $step))->toBeFalse()
        ->and($otherUser->can('delete', $step))->toBeFalse();
});
