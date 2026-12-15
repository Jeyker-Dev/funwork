<?php

use App\Actions\TaskSteps\AddTaskStepAction;
use App\Actions\TaskSteps\MoveTaskStepAction;
use App\Enums\TaskStepMoveDirection;
use App\Enums\TaskStepStatus;
use App\Models\AgentRun;
use App\Models\AiConnection;
use App\Models\AiConversation;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

it('lists task steps in order and shows the empty state when there are none', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $emptyTask = Task::factory()->create(['project_id' => $project->id]);

    Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $emptyTask->id])
        ->assertOk()
        ->assertSee('Steps')
        ->assertSee('No steps yet. Discuss this task in Ask to agree on the steps.')
        ->assertSee('Discuss in Ask')
        ->assertSeeHtml('aria-label="Add a step"')
        ->assertSeeHtml('aria-label="Add"');

    $taskWithSteps = Task::factory()->create(['project_id' => $project->id]);
    $run = AgentRun::factory()->create([
        'user_id' => $owner->id,
        'project_id' => $project->id,
        'task_id' => $taskWithSteps->id,
    ]);

    TaskStep::factory()->for($taskWithSteps)->running()->create([
        'title' => 'Write the feature test',
        'position' => 1,
    ]);
    TaskStep::factory()->for($taskWithSteps)->done($run)->create([
        'title' => 'Add the list_inbox_items tool',
        'position' => 0,
    ]);
    TaskStep::factory()->for($taskWithSteps)->create([
        'title' => 'Update the inbox docs',
        'position' => 2,
    ]);

    Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $taskWithSteps->id])
        ->assertOk()
        ->assertSeeHtml('<ol aria-label="Steps"')
        ->assertSeeInOrder([
            'Add the list_inbox_items tool',
            'Done',
            'Run #'.$run->id,
            'Write the feature test',
            'Running',
            'Update the inbox docs',
            'Pending',
        ])
        ->assertSee(route('show.agent-run', [$project, $taskWithSteps, $run]))
        ->assertSeeHtml('aria-label="Reorder step"')
        ->assertSeeHtml('aria-label="Move step up"')
        ->assertSeeHtml('aria-label="Move step down"')
        ->assertDontSee('No steps yet. Discuss this task in Ask to agree on the steps.');
});

it('adds a step from the panel and clears the input', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $panel = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->set('newStepTitle', '  Add the list_inbox_items tool  ')
        ->call('addStep', '  Add the list_inbox_items tool  ')
        ->assertHasNoErrors()
        ->assertSet('newStepTitle', '')
        ->assertSee('Add the list_inbox_items tool')
        ->assertSee('Pending');

    $step = $task->steps()->firstOrFail();

    $panel->assertSeeHtml('wire:key="task-step-'.$step->id.'"')
        ->call('addStep', '   ')
        ->assertHasErrors(['newStepTitle']);

    $this->assertDatabaseHas('task_steps', [
        'task_id' => $task->id,
        'title' => 'Add the list_inbox_items tool',
        'position' => 0,
        'status' => TaskStepStatus::Pending->value,
    ]);
    expect($task->steps()->count())->toBe(1);
});

it('moves a step from the panel and updates the list order', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);

    $first = TaskStep::factory()->for($task)->create(['title' => 'First step', 'position' => 0]);
    $second = TaskStep::factory()->for($task)->create(['title' => 'Second step', 'position' => 1]);

    $component = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->call('moveStepUp', $second->id)
        ->assertHasNoErrors()
        ->assertSeeInOrder(['Second step', 'First step']);

    expect($second->fresh()->position)->toBe(0)
        ->and($first->fresh()->position)->toBe(1);

    $component->call('moveStepDown', $second->id)
        ->assertHasNoErrors()
        ->assertSeeInOrder(['First step', 'Second step']);

    expect($first->fresh()->position)->toBe(0)
        ->and($second->fresh()->position)->toBe(1);
});

it('forbids another user from adding or moving task steps', function (): void {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create(['project_id' => $project->id]);
    $first = TaskStep::factory()->for($task)->create(['title' => 'First step', 'position' => 0]);
    $second = TaskStep::factory()->for($task)->create(['title' => 'Second step', 'position' => 1]);

    expect(fn () => app(AddTaskStepAction::class)($intruder, $task, 'Intruder step'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(MoveTaskStepAction::class)($intruder, $second, TaskStepMoveDirection::Up))
        ->toThrow(AuthorizationException::class);

    Livewire::actingAs($intruder)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->assertForbidden();

    $addPanel = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id]);
    $moveUpPanel = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id]);
    $moveDownPanel = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id]);

    $project->update(['owner_id' => $intruder->id]);

    $addPanel->call('addStep', 'Unauthorized step')->assertForbidden();
    $moveUpPanel->call('moveStepUp', $second->id)->assertForbidden();
    $moveDownPanel->call('moveStepDown', $first->id)->assertForbidden();

    expect($task->steps()->pluck('title')->all())->toBe(['First step', 'Second step']);
});

it('preserves checklist toggle and discussInAsk behavior on the task detail panel', function (): void {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $task = Task::factory()->create([
        'project_id' => $project->id,
        'description' => "- [ ] First criterion\n- [ ] Second criterion",
    ]);
    AiConnection::factory()->default()->create(['user_id' => $owner->id]);

    $panel = Livewire::actingAs($owner)
        ->test('projects.tasks.task-detail-panel', ['project' => $project, 'taskId' => $task->id])
        ->call('toggleChecklistItem', 0)
        ->assertSet('form.description', "- [x] First criterion\n- [ ] Second criterion");

    expect($task->fresh()->description)->toBe("- [x] First criterion\n- [ ] Second criterion");

    $panel->call('discussInAsk');

    $conversation = AiConversation::query()
        ->where('project_id', $project->id)
        ->where('task_id', $task->id)
        ->firstOrFail();

    $panel->assertRedirect(route('project.ask', [$project, $conversation]));
});
