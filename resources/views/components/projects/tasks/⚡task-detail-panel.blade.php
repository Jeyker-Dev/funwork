<?php

use App\Actions\AiConversations\StartAiConversationAction;
use App\Actions\TaskSteps\AddTaskStepAction;
use App\Actions\TaskSteps\MoveTaskStepAction;
use App\Enums\AreaColor;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskStepMoveDirection;
use App\Enums\TaskStepStatus;
use App\Exceptions\BusinessRuleException;
use App\Livewire\Forms\TaskForm;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStep;
use App\Models\User;
use App\Support\DateHelper;
use App\Support\MarkdownChecklist;
use App\Support\TaskDuePresenter;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    public Project $project;

    #[Locked]
    public int $taskId;

    public TaskForm $form;

    public bool $editingDescription = false;

    public bool $confirmingDelete = false;

    public bool $deleted = false;

    public bool $showAllRuns = false;

    public string $newStepTitle = '';

    public function mount(Project $project, int $taskId): void
    {
        $this->authorize('view', $project);

        $task = Task::with(['area', 'users'])
            ->where('project_id', $project->id)
            ->findOrFail($taskId);

        $this->authorize('view', $task);

        $this->project = $project;
        $this->taskId = $task->id;
        $this->form->setTask($task);
    }

    public function save(): void
    {
        $task = $this->loadAuthorizedTask('update');
        $previousStatus = $task->status;

        $this->form->update($task);
        $task->refresh()->load('area', 'users');
        $this->form->setTask($task);
        $this->editingDescription = false;

        $announcement = $previousStatus !== $task->status
            ? "Moved \"{$task->title}\" to {$task->status->value}."
            : null;

        $this->dispatch('task-updated', announcement: $announcement);
    }

    /**
     * @param  array{taskId?: int, projectId?: int, status?: string}  $event
     */
    #[On('echo-private:project.{project.id},.task.status.changed')]
    public function handleTaskStatusChanged(array $event = []): void
    {
        $status = TaskStatus::tryFrom((string) ($event['status'] ?? ''));

        if ((int) ($event['taskId'] ?? 0) !== $this->taskId || $status === null) {
            $this->skipRender();

            return;
        }

        $this->form->status = $status->value;
    }

    public function toggleChecklistItem(int $index): void
    {
        $task = $this->loadAuthorizedTask('update');

        try {
            $updated = MarkdownChecklist::toggle($this->form->description, $index);
        } catch (BusinessRuleException $exception) {
            Flux::toast($exception->getMessage(), variant: 'danger');

            return;
        }

        $this->form->description = $updated;
        $task->updateDescription($updated);

        $this->dispatch('task-updated');
    }

    public function toggleDescriptionEditor(): void
    {
        $this->editingDescription = ! $this->editingDescription;
    }

    public function expandRuns(): void
    {
        $this->showAllRuns = true;
    }

    public function addStep(string $title, AddTaskStepAction $addTaskStep): void
    {
        $this->resetErrorBag('newStepTitle');
        $task = $this->loadAuthorizedTask('update');

        try {
            ($addTaskStep)(Auth::user(), $task, $title);
        } catch (BusinessRuleException $exception) {
            $this->addError('newStepTitle', $exception->getMessage());

            return;
        }

        $this->newStepTitle = '';
    }

    public function moveStepUp(int $stepId, MoveTaskStepAction $moveTaskStep): void
    {
        $this->moveStep($stepId, TaskStepMoveDirection::Up, $moveTaskStep);
    }

    public function moveStepDown(int $stepId, MoveTaskStepAction $moveTaskStep): void
    {
        $this->moveStep($stepId, TaskStepMoveDirection::Down, $moveTaskStep);
    }

    public function discussInAsk(StartAiConversationAction $startConversation): void
    {
        $this->authorize('view', $this->project);
        $task = $this->loadAuthorizedTask('view');

        try {
            $conversation = $startConversation(
                user: Auth::user(),
                project: $this->project,
                task: $task,
            );
        } catch (BusinessRuleException $exception) {
            Flux::toast($exception->getMessage(), variant: 'danger');

            return;
        }

        $this->redirect(route('project.ask', [$this->project, $conversation]), navigate: true);
    }

    public function requestDelete(): void
    {
        $this->loadAuthorizedTask('delete');
        $this->confirmingDelete = true;
    }

    public function cancelDelete(): void
    {
        $this->confirmingDelete = false;
    }

    public function deleteTask(): void
    {
        $task = $this->loadAuthorizedTask('delete');
        $title = $task->title;

        $task->delete();
        $this->deleted = true;
        $this->confirmingDelete = false;

        Flux::toast('Task deleted.', variant: 'success');
        $this->dispatch('task-deleted', announcement: "Deleted \"{$title}\".");
    }

    public function close(): void
    {
        $this->dispatch('close-task-panel');
    }

    public function with(): array
    {
        $task = $this->deleted
            ? null
            : Task::with(['area', 'latestAgentRun:agent_runs.id,agent_runs.task_id,agent_runs.status'])->where('project_id', $this->project->id)->find($this->taskId);

        if ($task === null) {
            return [
                'task' => null,
                'areas' => $this->project->areas,
                'selectedStatus' => TaskStatus::Todo,
                'selectedArea' => null,
                'due' => null,
                'createdLabel' => '—',
                'descriptionHtml' => '',
                'steps' => new Collection,
                'agentRunsCount' => 0,
                'visibleRuns' => new Collection,
            ];
        }

        $timezone = DateHelper::userTimezone();
        $localToday = DateHelper::userToday();
        $selectedStatus = TaskStatus::tryFrom($this->form->status) ?? $task->status;
        $selectedArea = $this->form->areaId
            ? $this->project->areas->firstWhere('id', (int) $this->form->areaId)
            : null;
        $due = TaskDuePresenter::fromDateString($this->form->dueDate, $selectedStatus, $localToday);
        $steps = $task->steps()->with('completedByRun')->get();

        $user = Auth::user();
        $agentRuns = $user instanceof User
            ? $task->agentRuns()
                ->ownedBy($user)
                ->with('companionDevice:id,name')
                ->withExists([
                    'permissions as has_pending_permission' => fn (Builder $query): Builder => $query->activePending(),
                ])
                ->latest('id')
                ->get()
            : new Collection;

        $agentRunsCount = $agentRuns->count();

        return [
            'task' => $task,
            'areas' => $this->project->areas,
            'selectedStatus' => $selectedStatus,
            'selectedArea' => $selectedArea,
            'due' => $due,
            'createdLabel' => $task->created_at?->timezone($timezone)->format('M j') ?? '—',
            'descriptionHtml' => MarkdownChecklist::toInteractiveHtml($this->form->description),
            'steps' => $steps,
            'agentRunsCount' => $agentRunsCount,
            'visibleRuns' => $this->showAllRuns ? $agentRuns : $agentRuns->take(3),
        ];
    }

    private function moveStep(int $stepId, TaskStepMoveDirection $direction, MoveTaskStepAction $moveTaskStep): void
    {
        $task = $this->loadAuthorizedTask('view');

        $step = TaskStep::with('task.project')
            ->where('task_id', $task->id)
            ->findOrFail($stepId);

        $this->authorize('update', $step);

        ($moveTaskStep)(Auth::user(), $step, $direction);
    }

    private function loadAuthorizedTask(string $ability): Task
    {
        $task = Task::with(['area', 'users'])
            ->where('project_id', $this->project->id)
            ->findOrFail($this->taskId);

        $this->authorize($ability, $task);

        return $task;
    }
};
?>

<div>
@if($task !== null)
<div
    x-data
    x-init="$nextTick(() => $refs.panelTitle?.focus())"
    x-on:keydown.escape.window="if (document.querySelector('dialog[open]')) { return; } if ($wire.confirmingDelete) { $wire.cancelDelete() } else { $wire.close() }"
    class="fixed inset-0 z-50 flex justify-end"
    role="dialog"
    aria-modal="true"
    aria-labelledby="task-panel-heading-{{ $taskId }}"
>
    <div
        wire:click="close"
        aria-hidden="true"
        class="fixed inset-0 bg-zinc-950/20 dark:bg-black/60 backdrop-blur-[2px] transition-opacity"
    ></div>

    <aside class="relative z-10 w-full md:w-[480px] h-full bg-surface-card border-l border-ghost shadow-2xl flex flex-col justify-between overflow-hidden">
        <form wire:submit.prevent="save" class="flex flex-col h-full min-h-0">
            <div class="flex-1 overflow-y-auto p-5 sm:p-6 space-y-6 tasks-scroll">
                {{-- Top bar: Status selector + Close --}}
                <div class="flex items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2 min-w-0">
                        <div class="inline-flex items-center gap-2 rounded-full bg-surface-low px-3 py-1.5 border border-ghost">
                            <span class="size-2 rounded-full shrink-0 {{ $selectedStatus->dot() }}" aria-hidden="true"></span>
                            <label for="panel-status-{{ $taskId }}" class="sr-only">Status</label>
                            <select
                                id="panel-status-{{ $taskId }}"
                                wire:model.live="form.status"
                                class="bg-transparent text-xs font-medium text-ink focus:outline-none cursor-pointer pr-1"
                            >
                                @foreach(TaskStatus::cases() as $statusOption)
                                    <option value="{{ $statusOption->value }}" class="bg-surface-card text-ink">
                                        {{ $statusOption->value }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        @if($task->isReadyToReview() && $selectedStatus === TaskStatus::Doing)
                            <span
                                data-test="task-ready-to-review"
                                class="inline-flex items-center px-2 py-0.5 rounded-full border text-[11px] font-semibold border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                            >
                                {{ __('Ready to review') }}
                            </span>
                        @endif
                    </div>

                    <div class="flex items-center gap-1.5">
                        <flux:button
                            type="button"
                            size="sm"
                            variant="primary"
                            icon="chat-bubble-left-ellipsis"
                            wire:click="discussInAsk"
                            aria-label="{{ __('Discuss in Ask') }}"
                            data-test="discuss-in-ask-button"
                            class="shrink-0 max-md:min-h-11 max-sm:min-w-11 max-sm:gap-0 max-sm:px-2.5"
                        >
                            <span class="hidden sm:inline">{{ __('Discuss in Ask') }}</span>
                        </flux:button>

                        <button
                            type="button"
                            wire:click="close"
                            aria-label="Close panel"
                            class="inline-flex items-center justify-center size-9 max-md:min-h-11 max-md:min-w-11 rounded-lg text-ink-subtle hover:text-ink hover:bg-surface-low transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                        >
                            <flux:icon name="x-mark" class="size-4" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                {{-- Editable Title --}}
                <div class="space-y-1">
                    <label for="task-panel-heading-{{ $taskId }}" class="sr-only">Task title</label>
                    <input
                        id="task-panel-heading-{{ $taskId }}"
                        x-ref="panelTitle"
                        type="text"
                        wire:model="form.title"
                        placeholder="Task title"
                        class="w-full font-headline font-semibold text-xl text-ink leading-snug bg-transparent border border-transparent rounded-lg px-2.5 py-1.5 -mx-2.5 hover:bg-surface-low focus:bg-surface-low focus:border-brand-strong focus:outline-none transition-colors"
                    />
                    <flux:error name="form.title" />
                </div>

                {{-- Properties card --}}
                <div class="bg-surface-low rounded-xl p-4 space-y-3">
                    <div class="grid grid-cols-[96px_1fr] items-center gap-3 text-xs">
                        <label for="panel-area-{{ $taskId }}" class="font-medium text-ink-muted">Area</label>
                        <div class="flex items-center gap-2 min-w-0">
                            <span class="size-2 rounded-full shrink-0 {{ $selectedArea ? AreaColor::dotClassFor($selectedArea->color) : 'bg-zinc-400' }}" aria-hidden="true"></span>
                            <select
                                id="panel-area-{{ $taskId }}"
                                wire:model.live="form.areaId"
                                class="w-full bg-transparent text-xs font-medium text-ink rounded-md py-1 px-1.5 -ml-1.5 hover:bg-surface-high/60 focus:bg-surface-card focus:outline-none focus:ring-2 focus:ring-brand cursor-pointer"
                            >
                                <option value="" class="bg-surface-card text-ink">No area</option>
                                @foreach($areas as $areaOption)
                                    <option value="{{ $areaOption->id }}" class="bg-surface-card text-ink">
                                        {{ $areaOption->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-[96px_1fr] items-center gap-3 text-xs">
                        <label for="panel-priority-{{ $taskId }}" class="font-medium text-ink-muted">Priority</label>
                        <div>
                            <select
                                id="panel-priority-{{ $taskId }}"
                                wire:model.live="form.priority"
                                @class([
                                    'text-xs font-medium rounded-md py-1 px-2 -ml-2 focus:outline-none focus:ring-2 focus:ring-brand cursor-pointer',
                                    'bg-danger-tint text-danger dark:bg-red-950/50 dark:text-red-400' => $form->priority === TaskPriority::High->value,
                                    'bg-transparent text-ink hover:bg-surface-high/60 focus:bg-surface-card' => $form->priority !== TaskPriority::High->value,
                                ])
                            >
                                @foreach(TaskPriority::cases() as $priorityOption)
                                    <option value="{{ $priorityOption->value }}" class="bg-surface-card text-ink">
                                        {{ $priorityOption->value }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-[96px_1fr] items-center gap-3 text-xs">
                        <label for="panel-due-{{ $taskId }}" class="font-medium text-ink-muted">Due date</label>
                        <div class="flex flex-wrap items-center gap-2 min-w-0">
                            <input
                                id="panel-due-{{ $taskId }}"
                                type="date"
                                wire:model.live="form.dueDate"
                                class="bg-surface-card border border-ghost rounded-lg px-2 py-1 text-xs font-medium text-ink focus:outline-none focus:border-brand-strong"
                            />
                            @if($due)
                                <span @class([
                                    'text-xs font-medium',
                                    'text-danger dark:text-red-400' => $due->isOverdue,
                                    'text-ink-muted' => ! $due->isOverdue,
                                ])>
                                    {{ $due->panelLabel }}
                                </span>
                            @endif
                        </div>
                    </div>

                    <div class="grid grid-cols-[96px_1fr] items-center gap-3 text-xs">
                        <span class="font-medium text-ink-muted">Created</span>
                        <span class="font-medium text-ink">{{ $createdLabel }}</span>
                    </div>
                </div>

                {{-- Description (Markdown + Checklists) --}}
                <div class="space-y-3">
                    <div class="flex items-center justify-between">
                        <h3 class="font-headline font-semibold text-xs text-ink-muted">Description</h3>

                        <button
                            type="button"
                            wire:click="toggleDescriptionEditor"
                            class="text-xs font-medium text-accent-content hover:underline cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded px-1.5 py-0.5"
                        >
                            {{ $editingDescription ? 'Preview' : 'Edit' }}
                        </button>
                    </div>

                    @if($editingDescription)
                        <div class="space-y-1.5">
                            <label for="panel-description-{{ $taskId }}" class="sr-only">Description</label>
                            <textarea
                                id="panel-description-{{ $taskId }}"
                                wire:model="form.description"
                                rows="7"
                                placeholder="Write markdown or checklist items (- [ ] ...)"
                                class="w-full rounded-xl bg-surface-low border border-ghost p-3 text-sm text-ink leading-relaxed focus:bg-surface-card focus:border-brand-strong focus:outline-none"
                            ></textarea>
                            <flux:error name="form.description" />
                        </div>
                    @else
                        @if(filled($form->description))
                            <div class="markdown-content text-sm leading-relaxed">
                                {!! $descriptionHtml !!}
                            </div>
                        @else
                            <p class="text-sm text-ink-subtle">No description yet.</p>
                        @endif
                        <flux:error name="form.description" />
                    @endif
                </div>

                {{-- Steps --}}
                <section aria-labelledby="panel-steps-{{ $taskId }}" class="space-y-3 pt-4 border-t border-ghost">
                    <div class="flex items-center justify-between gap-2">
                        <h3 id="panel-steps-{{ $taskId }}" class="font-headline font-semibold text-xs text-ink-muted">
                            {{ __('Steps') }}
                        </h3>
                        <span class="font-mono text-xs text-ink-muted tabular-nums">
                            {{ $steps->count() }}
                        </span>
                    </div>

                    @if($steps->isEmpty())
                        <div class="rounded-xl border border-ghost bg-surface-low/60 p-3.5 space-y-2.5">
                            <p class="text-sm text-ink-subtle">
                                {{ __('No steps yet. Discuss this task in Ask to agree on the steps.') }}
                            </p>
                            <flux:button
                                type="button"
                                size="sm"
                                variant="outline"
                                icon="chat-bubble-left-ellipsis"
                                wire:click="discussInAsk"
                                data-test="steps-empty-discuss-in-ask-button"
                                class="max-md:min-h-11"
                            >
                                {{ __('Discuss in Ask') }}
                            </flux:button>
                        </div>
                    @else
                        <ol aria-label="{{ __('Steps') }}" class="space-y-2">
                            @foreach($steps as $step)
                                <li
                                    wire:key="task-step-{{ $step->id }}"
                                    class="group flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 p-2.5 rounded-lg bg-surface-card border border-ghost hover:bg-surface-low/60 transition-colors"
                                >
                                    <div class="flex-1 min-w-0 flex items-center gap-2">
                                        <span class="w-5 text-xs font-mono font-medium text-ink-muted tabular-nums shrink-0">
                                            {{ $loop->iteration }}
                                        </span>
                                        <span class="text-sm font-medium text-ink min-w-0 break-words">
                                            {{ $step->title }}
                                        </span>
                                    </div>

                                    <div class="flex items-center gap-1 shrink-0">
                                        <button
                                            type="button"
                                            aria-label="{{ __('Reorder step') }}"
                                            class="size-7 max-md:min-h-11 max-md:min-w-11 rounded-lg flex items-center justify-center text-ink-muted sm:hover:text-ink sm:hover:bg-surface-low focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand transition-colors cursor-grab"
                                        >
                                            <flux:icon name="bars-2" class="size-4" aria-hidden="true" />
                                        </button>

                                        <button
                                            type="button"
                                            wire:click="moveStepUp({{ $step->id }})"
                                            @disabled($loop->first)
                                            aria-label="{{ __('Move step up') }}"
                                            class="size-7 max-md:min-h-11 max-md:min-w-11 rounded-lg flex items-center justify-center text-ink-muted hover:text-ink hover:bg-surface-low disabled:opacity-40 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand transition-colors cursor-pointer"
                                        >
                                            <flux:icon name="arrow-up" class="size-4" aria-hidden="true" />
                                        </button>

                                        <button
                                            type="button"
                                            wire:click="moveStepDown({{ $step->id }})"
                                            @disabled($loop->last)
                                            aria-label="{{ __('Move step down') }}"
                                            class="size-7 max-md:min-h-11 max-md:min-w-11 rounded-lg flex items-center justify-center text-ink-muted hover:text-ink hover:bg-surface-low disabled:opacity-40 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand transition-colors cursor-pointer"
                                        >
                                            <flux:icon name="arrow-down" class="size-4" aria-hidden="true" />
                                        </button>
                                    </div>

                                    <div class="w-full sm:w-auto pl-7 sm:pl-0 flex items-center gap-2 shrink-0">
                                        <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-medium {{ $step->status->chipClasses() }}">
                                            @if($step->status === TaskStepStatus::Running)
                                                <span class="size-1.5 rounded-full bg-brand shrink-0" aria-hidden="true"></span>
                                            @elseif($step->status === TaskStepStatus::Done)
                                                <flux:icon name="check" class="size-3 shrink-0" aria-hidden="true" />
                                            @endif
                                            <span>{{ __($step->status->label()) }}</span>
                                        </span>

                                        @if($step->completed_by_run_id !== null)
                                            <a
                                                href="{{ route('show.agent-run', [$project, $task, $step->completed_by_run_id]) }}"
                                                wire:navigate
                                                class="text-xs font-mono text-accent-content hover:underline rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                            >
                                                {{ __('Run #:id', ['id' => $step->completed_by_run_id]) }}
                                            </a>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif

                    <div class="space-y-1.5 pt-1">
                        <div class="flex items-center gap-2">
                            <label for="panel-new-step-{{ $taskId }}" class="sr-only">{{ __('Add a step') }}</label>
                            <input
                                id="panel-new-step-{{ $taskId }}"
                                type="text"
                                wire:model="newStepTitle"
                                x-on:keydown.enter.prevent="if (! $event.isComposing) { $wire.addStep($wire.newStepTitle) }"
                                aria-label="{{ __('Add a step') }}"
                                @if($errors->has('newStepTitle')) aria-invalid="true" @endif
                                placeholder="{{ __('Add a step') }}"
                                class="flex-1 min-w-0 px-3 py-2 bg-surface-low border border-ghost rounded-lg text-sm text-ink placeholder-ink-subtle focus:bg-surface-card focus:border-brand-strong focus:outline-none"
                            />
                            <button
                                type="button"
                                x-on:click="$wire.addStep($wire.newStepTitle)"
                                aria-label="{{ __('Add') }}"
                                class="px-3.5 py-2 max-md:min-h-11 rounded-lg bg-surface-card border border-ghost hover:bg-surface-low text-xs font-semibold text-ink transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand shrink-0 cursor-pointer"
                            >
                                {{ __('Add') }}
                            </button>
                        </div>
                        <flux:error name="newStepTitle" />
                    </div>
                </section>

                {{-- Agent runs --}}
                <section aria-labelledby="panel-agent-runs-{{ $taskId }}" class="space-y-3 pt-4 border-t border-ghost">
                    <div class="flex items-center gap-2">
                        <h3 id="panel-agent-runs-{{ $taskId }}" class="font-headline font-semibold text-xs text-ink-muted">
                            {{ __('Agent runs') }}
                        </h3>
                        <span class="inline-flex items-center px-2 py-0.5 text-[11px] font-semibold text-ink-muted bg-surface-high/70 rounded-full tabular-nums">
                            {{ $agentRunsCount }}
                        </span>
                    </div>

                    @if($visibleRuns->isEmpty())
                        <p class="text-sm text-ink-subtle">
                            {{ __('No runs yet. Start one from a confirmed plan in Ask.') }}
                        </p>
                    @else
                        <div class="space-y-1.5">
                            @foreach($visibleRuns as $agentRun)
                                <a
                                    wire:key="panel-agent-run-{{ $agentRun->id }}"
                                    href="{{ route('show.agent-run', [$project, $task, $agentRun]) }}"
                                    wire:navigate
                                    class="group flex items-center justify-between gap-3 rounded-xl border border-ghost bg-surface-low/60 hover:bg-surface-low hover:border-brand/30 p-3 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                >
                                    <div class="flex items-start gap-2.5 min-w-0 flex-1">
                                        <span
                                            @class([
                                                'size-2 rounded-full shrink-0 mt-1.5',
                                                $agentRun->status->dotClasses(),
                                            ])
                                            aria-hidden="true"
                                        ></span>

                                        <div class="min-w-0 flex-1 space-y-1">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="text-xs font-semibold text-ink">
                                                    {{ __($agentRun->status->label()) }}
                                                </span>

                                                @if((bool) $agentRun->has_pending_permission)
                                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold border border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300">
                                                        {{ __('Needs approval') }}
                                                    </span>
                                                @endif
                                            </div>

                                            <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-ink-muted min-w-0">
                                                <span class="truncate">
                                                    {{ $agentRun->companionDevice ? $agentRun->agent->label().' · '.$agentRun->companionDevice->name : $agentRun->agent->label() }}
                                                </span>

                                                <span class="font-mono text-[10px] text-ink bg-surface-high/70 px-1.5 py-0.5 rounded truncate max-w-full">
                                                    {{ $agentRun->branch_name }}
                                                </span>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="flex items-center gap-1.5 shrink-0">
                                        <span class="text-[11px] text-ink-subtle tabular-nums whitespace-nowrap">
                                            {{ $agentRun->created_at?->diffForHumans() }}
                                        </span>
                                        <flux:icon name="chevron-right" class="size-4 text-ink-subtle group-hover:text-ink transition-colors shrink-0" aria-hidden="true" />
                                    </div>
                                </a>
                            @endforeach
                        </div>

                        @if(! $showAllRuns && $agentRunsCount > 3)
                            <button
                                type="button"
                                wire:click="expandRuns"
                                class="text-xs font-medium text-accent-content hover:underline cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded py-1"
                            >
                                {{ __('View all runs (:count)', ['count' => $agentRunsCount]) }}
                            </button>
                        @endif
                    @endif
                </section>
            </div>

            {{-- Footer --}}
            <div class="border-t border-ghost bg-surface-card px-5 sm:px-6 py-4 shrink-0">
                @if($confirmingDelete)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-xs font-medium text-ink-muted">
                            Delete this task? This cannot be undone.
                        </p>

                        <div class="flex items-center gap-2 ml-auto">
                            <button
                                type="button"
                                wire:click="cancelDelete"
                                class="px-3 py-2 max-md:min-h-11 text-xs font-medium text-ink-muted hover:text-ink hover:bg-surface-low rounded-lg transition-colors cursor-pointer"
                            >
                                Cancel
                            </button>

                            <flux:button
                                type="button"
                                variant="danger"
                                size="sm"
                                wire:click="deleteTask"
                                class="max-md:min-h-11"
                            >
                                Confirm delete
                            </flux:button>
                        </div>
                    </div>
                @else
                    <div class="flex items-center justify-between gap-3">
                        <button
                            type="button"
                            wire:click="requestDelete"
                            class="px-3 py-2 max-md:min-h-11 text-xs font-medium text-ink-muted hover:text-ink hover:bg-surface-low rounded-lg transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                        >
                            Delete task
                        </button>

                        <flux:button type="submit" variant="primary" size="sm" class="max-md:min-h-11 px-5">
                            Save
                        </flux:button>
                    </div>
                @endif
            </div>
        </form>
    </aside>
</div>
@endif
</div>
