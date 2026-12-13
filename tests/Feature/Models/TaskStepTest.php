<?php

use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\Area;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use Illuminate\Support\Facades\DB;

it('returns steps ordered by position', function (): void {
    $task = Task::factory()->create();

    TaskStep::factory()->for($task)->create(['title' => 'Third', 'position' => 2]);
    TaskStep::factory()->for($task)->create(['title' => 'First', 'position' => 0]);
    TaskStep::factory()->for($task)->create(['title' => 'Second', 'position' => 1]);

    expect($task->steps->pluck('title')->all())->toBe(['First', 'Second', 'Third'])
        ->and($task->steps->pluck('position')->all())->toBe([0, 1, 2]);
});

it('deletes steps when the parent task is deleted', function (): void {
    $task = Task::factory()->create();
    $step = TaskStep::factory()->for($task)->create();

    $task->delete();

    expect(TaskStep::find($step->id))->toBeNull();
});

it('keeps the step and sets completed_by_run_id to null when the run is deleted', function (): void {
    $task = Task::factory()->create();
    $run = AgentRun::factory()->create([
        'user_id' => $task->project->owner_id,
        'project_id' => $task->project_id,
        'task_id' => $task->id,
    ]);

    $step = TaskStep::factory()->for($task)->done($run)->create();

    expect($step->completedByRun->is($run))->toBeTrue();

    $run->delete();

    $reloaded = $step->fresh();

    expect($reloaded)->not->toBeNull()
        ->and($reloaded->status)->toBe(TaskStepStatus::Done)
        ->and($reloaded->completed_by_run_id)->toBeNull()
        ->and($reloaded->completedByRun)->toBeNull();
});

it('defaults a new step status to pending', function (): void {
    $task = Task::factory()->create();

    $created = TaskStep::create([
        'task_id' => $task->id,
        'title' => 'Draft migration',
    ]);

    $fromFactory = TaskStep::factory()->for($task)->create();

    expect($created->status)->toBe(TaskStepStatus::Pending)
        ->and($created->fresh()->status)->toBe(TaskStepStatus::Pending)
        ->and($fromFactory->status)->toBe(TaskStepStatus::Pending)
        ->and($fromFactory->completed_by_run_id)->toBeNull();
});

it('rejects an unknown status value in the enum and cast', function (): void {
    $task = Task::factory()->create();

    $stepId = DB::table('task_steps')->insertGetId([
        'task_id' => $task->id,
        'title' => 'Invalid status step',
        'position' => 0,
        'status' => 'unknown',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $step = TaskStep::findOrFail($stepId);

    expect(TaskStepStatus::tryFrom('unknown'))->toBeNull()
        ->and(fn (): TaskStepStatus => TaskStepStatus::from('unknown'))->toThrow(ValueError::class)
        ->and(fn () => $step->status)->toThrow(ValueError::class);
});

it('preserves existing Task::with(area) and Task::create behavior', function (): void {
    $project = Project::factory()->create();
    $area = Area::factory()->create(['project_id' => $project->id]);

    $created = Task::create([
        'title' => 'Regression check task',
        'project_id' => $project->id,
        'area_id' => $area->id,
    ]);

    $tasks = Task::with('area')->get();

    expect($created->exists)->toBeTrue()
        ->and($tasks)->toHaveCount(1)
        ->and($tasks->first()->relationLoaded('area'))->toBeTrue()
        ->and($tasks->first()->area->is($area))->toBeTrue();
});
