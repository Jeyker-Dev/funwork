<?php

use App\Actions\TaskSteps\AddTaskStepAction;
use App\Actions\TaskSteps\MoveTaskStepAction;
use App\Enums\TaskStepMoveDirection;
use App\Enums\TaskStepStatus;
use App\Exceptions\TaskSteps\EmptyTaskStepTitleException;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;

it('appends a task step with position max plus one and status pending', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $first = app(AddTaskStepAction::class)($owner, $task, '  Draft migration  ');
    $second = app(AddTaskStepAction::class)($owner, $task, 'Write tests');

    expect($first->title)->toBe('Draft migration')
        ->and($first->position)->toBe(0)
        ->and($first->status)->toBe(TaskStepStatus::Pending)
        ->and($first->completed_by_run_id)->toBeNull();

    expect($second->title)->toBe('Write tests')
        ->and($second->position)->toBe(1)
        ->and($second->status)->toBe(TaskStepStatus::Pending)
        ->and($task->steps()->pluck('title')->all())->toBe(['Draft migration', 'Write tests']);
});

it('rejects an empty or whitespace-only task step title', function (string $title): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    expect(fn () => app(AddTaskStepAction::class)($owner, $task, $title))
        ->toThrow(EmptyTaskStepTitleException::class);

    expect(TaskStep::query()->count())->toBe(0);
})->with([
    'empty' => '',
    'spaces' => '   ',
    'tabs and newlines' => "\t\n  ",
]);

it('swaps task step positions with the neighbor when moving up or down', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $first = TaskStep::factory()->for($task)->create(['title' => 'First', 'position' => 0]);
    $second = TaskStep::factory()->for($task)->create(['title' => 'Second', 'position' => 1]);
    $third = TaskStep::factory()->for($task)->create(['title' => 'Third', 'position' => 2]);

    app(MoveTaskStepAction::class)($owner, $second, TaskStepMoveDirection::Up);

    expect($task->steps()->pluck('title')->all())->toBe(['Second', 'First', 'Third'])
        ->and($second->fresh()->position)->toBe(0)
        ->and($first->fresh()->position)->toBe(1)
        ->and($third->fresh()->position)->toBe(2);

    app(MoveTaskStepAction::class)($owner, $second->fresh(), TaskStepMoveDirection::Down);

    expect($task->steps()->pluck('title')->all())->toBe(['First', 'Second', 'Third'])
        ->and($first->fresh()->position)->toBe(0)
        ->and($second->fresh()->position)->toBe(1)
        ->and($third->fresh()->position)->toBe(2);
});

it('does nothing when moving the first step up or the last step down', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $first = TaskStep::factory()->for($task)->create(['title' => 'First', 'position' => 0]);
    $second = TaskStep::factory()->for($task)->create(['title' => 'Second', 'position' => 1]);

    app(MoveTaskStepAction::class)($owner, $first, TaskStepMoveDirection::Up);

    expect($task->steps()->pluck('title')->all())->toBe(['First', 'Second'])
        ->and($first->fresh()->position)->toBe(0)
        ->and($second->fresh()->position)->toBe(1);

    app(MoveTaskStepAction::class)($owner, $second, TaskStepMoveDirection::Down);

    expect($task->steps()->pluck('title')->all())->toBe(['First', 'Second'])
        ->and($first->fresh()->position)->toBe(0)
        ->and($second->fresh()->position)->toBe(1);
});
