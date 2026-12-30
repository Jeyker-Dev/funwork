<?php

use App\Actions\Companion\CancelAgentRunAction;
use App\Actions\Companion\CompleteAgentRunAction;
use App\Actions\Companion\DecideAgentRunPermissionAction;
use App\Actions\Companion\SendAgentRunReplyAction;
use App\Enums\AgentKind;
use App\Enums\AgentPermissionStatus;
use App\Enums\AgentRunStatus;
use App\Enums\TaskStepStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Requests\AgentRuns\StoreAgentRunReplyRequest;
use App\Models\AgentRun;
use App\Models\AgentRunReply;
use App\Models\Project;
use App\Models\Task;
use App\Support\AgentRunPresenter;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app')]
#[Title('Agent Run')]
class extends Component
{
    private const string EXECUTE_PLAN_REPLY_BODY = 'Execute the plan.';

    #[Locked]
    public int $projectId;

    #[Locked]
    public int $taskId;

    #[Locked]
    public int $runId;

    public string $tab = 'activity';

    public bool $followLatest = true;

    public string $replyBody = '';

    public function mount(Project $project, Task $task, AgentRun $run): void
    {
        $this->authorize('view', $project);
        $this->authorize('view', $task);
        $this->authorize('view', $run);

        if ($task->project_id !== $project->id || $run->task_id !== $task->id || $run->project_id !== $project->id) {
            abort(404);
        }

        $this->projectId = $project->id;
        $this->taskId = $task->id;
        $this->runId = $run->id;
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->findOrFail($this->projectId);
    }

    #[Computed]
    public function task(): Task
    {
        return Task::query()
            ->where('project_id', $this->projectId)
            ->findOrFail($this->taskId);
    }

    #[Computed]
    public function run(): AgentRun
    {
        return AgentRun::query()
            ->where('project_id', $this->projectId)
            ->where('task_id', $this->taskId)
            ->with([
                'companionDevice:id,name,platform,companion_version',
                'events',
                'permissions',
                'replies.user:id,name',
                'task.steps',
            ])
            ->findOrFail($this->runId);
    }

    #[Computed]
    public function isActive(): bool
    {
        return $this->run->isActive();
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function viewData(): array
    {
        return app(AgentRunPresenter::class)->present($this->run);
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['activity', 'diff'], true)) {
            $this->tab = $tab;
        }
    }

    public function toggleFollowLatest(): void
    {
        $this->followLatest = ! $this->followLatest;
    }

    public function approvePermission(
        int $permissionId,
        DecideAgentRunPermissionAction $decidePermission,
        AgentRunPresenter $presenter,
    ): void {
        $this->resetErrorBag('permission');

        $run = $this->loadAuthorizedRun('decidePermission');
        $permission = $run->permissions()->whereKey($permissionId)->firstOrFail();

        $optionId = $presenter->allowOptionId($permission);
        if ($optionId === null) {
            $this->addError('permission', __('No allow option is available for this permission request.'));

            return;
        }

        $this->submitPermissionDecision($decidePermission, $permission, $optionId);
    }

    public function denyPermission(
        int $permissionId,
        DecideAgentRunPermissionAction $decidePermission,
        AgentRunPresenter $presenter,
    ): void {
        $this->resetErrorBag('permission');

        $run = $this->loadAuthorizedRun('decidePermission');
        $permission = $run->permissions()->whereKey($permissionId)->firstOrFail();

        $optionId = $presenter->rejectOptionId($permission);
        if ($optionId === null) {
            $this->addError('permission', __('No deny option is available for this permission request.'));

            return;
        }

        $this->submitPermissionDecision($decidePermission, $permission, $optionId);
    }

    public function cancelRun(CancelAgentRunAction $cancelRun): void
    {
        $this->resetErrorBag('run');

        $run = $this->loadAuthorizedRun('cancel');

        try {
            $cancelRun(Auth::user(), $run);
        } catch (BusinessRuleException $exception) {
            $this->addError('run', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
            Flux::modal('confirm-cancel-agent-run-'.$this->runId)->close();

            return;
        }

        $this->clearRunCaches();
        Flux::modal('confirm-cancel-agent-run-'.$this->runId)->close();
        Flux::toast(__('Run cancellation requested.'), variant: 'success');
    }

    public function finishRun(CompleteAgentRunAction $completeRun): void
    {
        $this->resetErrorBag('run');

        $run = $this->loadAuthorizedRun('finish');

        try {
            $completeRun(Auth::user(), $run);
        } catch (BusinessRuleException $exception) {
            $this->addError('run', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
            $this->clearRunCaches();

            return;
        }

        $this->clearRunCaches();
        Flux::toast(__('Run finished.'), variant: 'success');
    }

    public function sendReply(SendAgentRunReplyAction $sendReply): void
    {
        $this->submitReply($sendReply, $this->replyBody);
    }

    public function executePlan(SendAgentRunReplyAction $sendReply): void
    {
        $this->submitReply($sendReply, self::EXECUTE_PLAN_REPLY_BODY, AgentRunReply::MODE_BUILD);
    }

    private function submitReply(SendAgentRunReplyAction $sendReply, string $body, ?string $modeId = null): void
    {
        $this->resetErrorBag('replyBody');

        $this->authorize('view', $this->project);
        $this->authorize('view', $this->task);
        $run = $this->loadAuthorizedRun('view');

        $replyRequest = new StoreAgentRunReplyRequest;
        $validator = Validator::make(
            [
                'body' => trim($body),
                'mode_id' => $modeId,
            ],
            $replyRequest->rules(),
            $replyRequest->messages(),
        );

        if ($validator->fails()) {
            $firstError = $validator->errors()->first('body') ?: $validator->errors()->first('mode_id');
            $this->addError('replyBody', $firstError);

            return;
        }

        try {
            $validated = $validator->validated();
            $sendReply($run, Auth::user(), $validated['body'], $validated['mode_id'] ?? null);
        } catch (BusinessRuleException $exception) {
            $this->addError('replyBody', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
            $this->clearRunCaches();

            return;
        }

        if ($modeId === null) {
            $this->replyBody = '';
        }

        $this->clearRunCaches();
        Flux::toast(__('Reply sent.'), variant: 'success');
    }

    private function loadAuthorizedRun(string $ability): AgentRun
    {
        $run = AgentRun::query()
            ->where('project_id', $this->projectId)
            ->where('task_id', $this->taskId)
            ->findOrFail($this->runId);

        $this->authorize($ability, $run);

        return $run;
    }

    private function submitPermissionDecision(
        DecideAgentRunPermissionAction $decidePermission,
        \App\Models\AgentRunPermission $permission,
        string $optionId,
    ): void {
        try {
            $decidePermission(Auth::user(), $permission, $optionId);
        } catch (BusinessRuleException $exception) {
            $this->addError('permission', $exception->getMessage());
            Flux::toast($exception->getMessage(), variant: 'danger');
            $this->clearRunCaches();

            return;
        }

        $this->clearRunCaches();
    }

    private function clearRunCaches(): void
    {
        unset($this->run, $this->isActive, $this->viewData);
    }
};
?>

@php
    $project = $this->project;
    $task = $this->task;
    $run = $this->run;
    $viewData = $this->viewData;
    $timeline = $viewData['timeline'];
    $runToolsUsage = \App\Support\RunToolsUsage::fromTimeline(
        array_merge($timeline, $viewData['resolvedCommands']),
        $run->permissions()
            ->where('status', \App\Enums\AgentPermissionStatus::Denied)
            ->get(['title', 'kind'])
            ->map(static fn ($permission): array => ['title' => $permission->title, 'kind' => $permission->kind])
            ->all(),
    );
    $resolvedCommands = $viewData['resolvedCommands'];
    $resolvedCommandsCount = $viewData['resolvedCommandsCount'];
    $resolvedCommandsAllSucceeded = $viewData['resolvedCommandsAllSucceeded'];
    $pendingPermissions = $viewData['pendingPermissions'];
    $activityEventCount = count($timeline) + $resolvedCommandsCount;
    $plan = $viewData['plan'];
    $criteria = $viewData['criteria'];
    $diff = $viewData['diff'];
    $risks = $viewData['risks'];
    $diffStat = is_array($run->diff_stat) ? $run->diff_stat : null;
    $diffFilesCount = $diffStat['files'] ?? $diffStat['files_changed'] ?? count($diff['files']);
    $diffInsertions = (int) ($diffStat['insertions'] ?? 0);
    $diffDeletions = (int) ($diffStat['deletions'] ?? 0);
    $cancelModalName = 'confirm-cancel-agent-run-'.$run->id;
    $checkoutCommand = "git checkout {$run->branch_name}";
@endphp

<div
    @if ($this->isActive) wire:poll.2s @endif
    class="max-w-7xl mx-auto w-full py-2 sm:py-4 space-y-6 min-w-0"
>
    {{-- Header Card --}}
    <header class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 sm:p-6 space-y-4 min-w-0">
        <nav aria-label="{{ __('Breadcrumb') }}" class="flex flex-wrap items-center gap-2 text-xs font-medium text-ink-muted">
            <a href="{{ route('projects.show', $project) }}" wire:navigate class="hover:text-ink transition-colors truncate max-w-[12rem]">
                {{ $project->name }}
            </a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('project.tasks', ['project' => $project, 'task' => $task->id]) }}" wire:navigate class="hover:text-ink transition-colors truncate max-w-[16rem]">
                {{ $task->title }}
            </a>
            <span aria-hidden="true">/</span>
            <span class="px-2 py-0.5 rounded-full bg-brand-tint text-brand-deep dark:text-blue-300 font-semibold">
                {{ __('Run #:id', ['id' => $run->id]) }}
            </span>
        </nav>

        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4 min-w-0">
            <div class="space-y-1.5 min-w-0">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="font-headline font-bold text-2xl sm:text-3xl text-ink tracking-tight break-words">
                        {{ $task->title }}
                    </h1>

                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border text-xs font-semibold {{ $run->status->badgeClasses() }}">
                        <span class="size-1.5 rounded-full shrink-0 {{ $run->status->dotClasses() }}" aria-hidden="true"></span>
                        {{ __($run->status->label()) }}
                    </span>
                </div>

                @if (filled($viewData['sessionTitle']))
                    <p class="text-sm text-ink-muted break-words">
                        {{ $viewData['sessionTitle'] }}
                    </p>
                @endif
            </div>

            @if ($run->isActive())
                <div class="shrink-0 flex items-center gap-2">
                    @if ($run->status === AgentRunStatus::WaitingForUser)
                        <flux:button
                            type="button"
                            size="sm"
                            variant="filled"
                            icon="check"
                            wire:click="finishRun"
                            data-test="finish-run-button"
                            class="max-md:min-h-11"
                        >
                            {{ __('Finish run') }}
                        </flux:button>
                    @endif

                    @if ($run->isCancelRequested())
                        <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-surface-low text-xs font-medium text-ink-muted">
                            {{ __('Cancelling…') }}
                        </span>
                    @else
                        <flux:modal.trigger :name="$cancelModalName">
                            <flux:button
                                type="button"
                                size="sm"
                                variant="danger"
                                icon="x-mark"
                                data-test="cancel-run-trigger"
                                class="max-md:min-h-11"
                            >
                                {{ __('Cancel run') }}
                            </flux:button>
                        </flux:modal.trigger>
                    @endif
                </div>
            @endif
        </div>

        <div
            class="flex flex-wrap items-center gap-x-5 gap-y-2 pt-1 text-xs text-ink-muted min-w-0"
            x-data="{
                copiedBranch: false,
                timer: null,
                async copyBranch() {
                    clearTimeout(this.timer);
                    try {
                        await navigator.clipboard.writeText(@js($run->branch_name));
                        this.copiedBranch = true;
                        this.timer = setTimeout(() => this.copiedBranch = false, 2000);
                    } catch (e) {}
                }
            }"
        >
            <span class="inline-flex items-center gap-1.5 font-medium text-ink">
                <flux:icon.cpu-chip class="size-4 text-accent-content" aria-hidden="true" />
                {{ $run->agent->label() }}
            </span>

            @if ($run->companionDevice)
                <span class="inline-flex items-center gap-1.5">
                    <flux:icon.computer-desktop class="size-4" aria-hidden="true" />
                    {{ $run->companionDevice->name }}
                </span>
            @endif

            <span class="inline-flex items-center gap-1.5 rounded-lg bg-surface-low px-2 py-1 font-mono text-ink">
                <flux:icon.code-bracket class="size-3.5 text-ink-muted" aria-hidden="true" />
                <span>{{ $run->branch_name }}</span>
                <button
                    type="button"
                    x-on:click="copyBranch()"
                    aria-label="{{ __('Copy branch name') }}"
                    class="ml-1 text-ink-muted hover:text-ink transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded"
                >
                    <flux:icon x-show="!copiedBranch" name="clipboard-document" variant="micro" class="size-3.5" aria-hidden="true" />
                    <flux:icon x-show="copiedBranch" x-cloak name="check" variant="micro" class="size-3.5 text-emerald-500" aria-hidden="true" />
                </button>
            </span>

            <span class="inline-flex items-center gap-1.5">
                <flux:icon.clock class="size-4" aria-hidden="true" />
                @if ($run->started_at === null)
                    <span wire:key="run-duration-queued-{{ $run->id }}" data-test="run-queued-time">
                        @if ($run->isActive())
                            {{ __('Queued :time · Not started yet', ['time' => $run->created_at?->diffForHumans() ?? __('just now')]) }}
                        @else
                            {{ __('Queued :time · Never started', ['time' => $run->created_at?->diffForHumans() ?? __('just now')]) }}
                        @endif
                    </span>
                @elseif ($run->isActive())
                    <span
                        wire:key="run-duration-active-{{ $run->id }}"
                        data-test="run-live-timer"
                        x-data="{
                            startedAtMs: {{ $run->started_at->getTimestampMs() }},
                            formatted: '',
                            intervalId: null,
                            init() {
                                this.update();
                                this.intervalId = setInterval(() => this.update(), 1000);
                            },
                            destroy() {
                                if (this.intervalId !== null) {
                                    clearInterval(this.intervalId);
                                    this.intervalId = null;
                                }
                            },
                            update() {
                                const elapsed = Math.max(0, Math.floor((Date.now() - this.startedAtMs) / 1000));
                                const hours = Math.floor(elapsed / 3600);
                                const minutes = Math.floor((elapsed % 3600) / 60);
                                const seconds = elapsed % 60;
                                const pad = (value) => String(value).padStart(2, '0');
                                this.formatted = hours > 0
                                    ? `${hours}:${pad(minutes)}:${pad(seconds)}`
                                    : `${minutes}:${pad(seconds)}`;
                            },
                        }"
                        class="inline-flex items-center gap-1.5"
                    >
                        <span>{{ __('Running for') }}</span>
                        <span wire:ignore x-text="formatted" class="tabular-nums font-medium text-ink">{{ $run->formattedElapsedDuration() }}</span>
                    </span>
                @elseif ($run->finished_at !== null)
                    <span wire:key="run-duration-finished-{{ $run->id }}" data-test="run-fixed-duration" class="tabular-nums">
                        {{ __('Ran for :duration', ['duration' => $run->formattedDuration()]) }}
                    </span>
                @else
                    <span wire:key="run-duration-started-{{ $run->id }}">
                        {{ __('Started :time', ['time' => $run->started_at->diffForHumans()]) }}
                    </span>
                @endif
            </span>
        </div>

        <flux:error name="run" />
    </header>

    {{-- Tabs --}}
    <div class="flex items-center gap-6 border-b border-ghost px-1">
        <button
            type="button"
            wire:click="setTab('activity')"
            data-test="tab-activity"
            aria-controls="run-activity-panel"
            @class([
                'inline-flex items-center gap-2 pb-3 text-sm font-semibold border-b-2 transition-colors cursor-pointer max-md:min-h-11 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand',
                'border-brand text-ink' => $tab === 'activity',
                'border-transparent text-ink-muted hover:text-ink' => $tab !== 'activity',
            ])
        >
            <span>{{ __('Activity') }}</span>
            <span class="px-2 py-0.5 rounded-full text-xs bg-surface-high text-ink-muted tabular-nums">
                {{ $activityEventCount }}
            </span>
        </button>

        <button
            type="button"
            wire:click="setTab('diff')"
            data-test="tab-diff"
            aria-controls="run-diff-panel"
            @class([
                'inline-flex items-center gap-2 pb-3 text-sm font-semibold border-b-2 transition-colors cursor-pointer max-md:min-h-11 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand',
                'border-brand text-ink' => $tab === 'diff',
                'border-transparent text-ink-muted hover:text-ink' => $tab !== 'diff',
            ])
        >
            <span>{{ __('Diff') }}</span>
            @if ($diffStat !== null)
                <span class="px-2 py-0.5 rounded-full text-xs bg-surface-low font-mono tabular-nums">
                    <span class="text-emerald-600 dark:text-emerald-400">+{{ $diffInsertions }}</span>
                    <span class="text-red-600 dark:text-red-400 ml-1">-{{ $diffDeletions }}</span>
                </span>
            @endif
        </button>
    </div>

    {{-- Main Two-Column Content --}}
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start min-w-0">
        {{-- Left Column: Activity or Diff --}}
        <section class="lg:col-span-8 space-y-4 min-w-0">
            @if ($tab === 'activity')
                <div id="run-activity-panel" class="space-y-4 min-w-0">
                <flux:error name="permission" />

                <div class="flex items-center justify-between gap-2 flex-wrap">
                    <h2 class="font-headline font-semibold text-sm text-ink">
                        {{ __('Activity') }}
                    </h2>

                    <button
                        type="button"
                        wire:click="toggleFollowLatest"
                        data-test="follow-latest-toggle"
                        aria-pressed="{{ $followLatest ? 'true' : 'false' }}"
                        aria-controls="run-activity-feed"
                        @class([
                            'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-xs font-semibold transition-colors cursor-pointer max-md:min-h-11 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand',
                            'bg-brand-tint border-brand/25 text-brand-deep dark:text-blue-300' => $followLatest,
                            'bg-surface-low border-ghost text-ink-muted hover:text-ink' => ! $followLatest,
                        ])
                    >
                        <span @class([
                            'size-1.5 rounded-full shrink-0',
                            'bg-brand' => $followLatest,
                            'bg-ink-muted' => ! $followLatest,
                        ]) aria-hidden="true"></span>
                        <span>{{ $followLatest ? __('Follow latest') : __('Paused') }}</span>
                    </button>
                </div>

                <div
                    id="run-activity-feed"
                    data-following="{{ $followLatest ? 'true' : 'false' }}"
                    data-event-count="{{ $activityEventCount }}"
                    class="space-y-4 min-w-0"
                    x-data="{
                        lastCount: {{ $activityEventCount }},
                        observer: null,
                        init() {
                            this.observer = new MutationObserver(() => {
                                const following = this.$el.dataset.following === 'true';
                                const nextCount = Number(this.$el.dataset.eventCount || 0);
                                if (following && nextCount > this.lastCount) {
                                    this.$nextTick(() => {
                                        const target = this.$refs.feedBottom;
                                        if (target) {
                                            const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                                            target.scrollIntoView({ block: 'nearest', behavior: reduced ? 'auto' : 'smooth' });
                                        }
                                    });
                                }
                                this.lastCount = nextCount;
                            });
                            this.observer.observe(this.$el, {
                                childList: true,
                                subtree: true,
                                attributes: true,
                                attributeFilter: ['data-event-count', 'data-following'],
                            });
                        },
                        destroy() {
                            if (this.observer) {
                                this.observer.disconnect();
                                this.observer = null;
                            }
                        }
                    }"
                >
                @if ($run->started_at || $run->created_at)
                    <div class="flex items-center justify-center py-1">
                        <span class="px-3 py-1 rounded-full bg-surface-low text-[11px] font-semibold uppercase tracking-wider text-ink-muted">
                            {{ __('Run initiated at :time', ['time' => ($run->started_at ?? $run->created_at)->format('H:i:s \U\T\C')]) }}
                        </span>
                    </div>
                @endif

                @if ($timeline === [] && $pendingPermissions === [] && $resolvedCommands === [])
                    <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-8 text-center space-y-2">
                        <p class="font-headline font-semibold text-base text-ink">
                            {{ $run->isActive() ? __('Waiting for agent activity…') : __('No activity recorded for this run.') }}
                        </p>
                        @if ($run->isActive())
                            <p class="text-sm text-ink-muted">
                                {{ __('Updates appear automatically every 2 seconds while the companion runs :agent.', ['agent' => $run->agent->label()]) }}
                            </p>
                        @endif
                    </div>
                @endif

                @if ($resolvedCommands !== [])
                    <details
                        data-test="resolved-commands"
                        class="bg-surface-card rounded-xl border border-ghost overflow-hidden min-w-0"
                    >
                        <summary class="px-4 py-2.5 flex items-center justify-between gap-3 text-xs font-medium text-ink hover:bg-surface-low/70 transition-colors cursor-pointer list-none select-none max-md:min-h-11">
                            <span class="inline-flex items-center gap-2 tabular-nums">
                                <flux:icon.command-line class="size-4 text-ink-muted shrink-0" aria-hidden="true" />
                                <span>
                                    {{ trans_choice(':count command|:count commands', $resolvedCommandsCount, ['count' => $resolvedCommandsCount]).($resolvedCommandsAllSucceeded ? ' ✓' : '') }}
                                </span>
                            </span>

                            <flux:icon.chevron-down class="size-4 text-ink-subtle shrink-0" aria-hidden="true" />
                        </summary>

                        <ul class="border-t border-ghost px-4 py-2.5 space-y-1.5 font-mono text-xs text-ink-muted bg-surface-low/50">
                            @foreach ($resolvedCommands as $command)
                                <li
                                    wire:key="resolved-command-{{ $command['toolCallId'] }}"
                                    class="flex items-center justify-between gap-3 min-w-0"
                                >
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span aria-hidden="true" @class([
                                            'shrink-0',
                                            'text-emerald-600 dark:text-emerald-400' => $command['statusKey'] === 'completed',
                                            'text-danger dark:text-red-400' => in_array($command['statusKey'], ['failed', 'error'], true),
                                            'text-ink-subtle' => ! in_array($command['statusKey'], ['completed', 'failed', 'error'], true),
                                        ])>{{ $command['statusKey'] === 'completed' ? '✓' : '✕' }}</span>
                                        <span class="text-ink break-all">{{ $command['title'] }}</span>
                                        @if (($command['count'] ?? 1) > 1)
                                            <span
                                                data-test="resolved-command-repeat-count"
                                                class="px-1.5 py-0.5 rounded-full bg-surface-high text-[10px] font-semibold text-ink-muted tabular-nums shrink-0"
                                            >×{{ $command['count'] }}</span>
                                        @endif
                                    </span>
                                    @if ($command['statusKey'] !== 'completed')
                                        <span class="text-[11px] shrink-0">{{ __($command['statusLabel']) }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif

                @include('components.projects.ask.tools-used', ['message' => $runToolsUsage])

                @php
                    $runTestEvidence = $viewData['testEvidence'];
                @endphp
                <div class="flex items-center gap-2 text-xs text-ink-muted" data-test="run-test-evidence">
                    <span class="font-semibold uppercase tracking-wider">{{ __('Tests') }}</span>
                    @if ($runTestEvidence->status() === 'passed')
                        <span class="text-success">{{ __('Passed') }}</span>
                        @if ($runTestEvidence->summary() !== null)
                            <span class="tabular-nums">{{ $runTestEvidence->summary() }}</span>
                        @endif
                        <code class="break-all">{{ $runTestEvidence->command() }}</code>
                    @elseif ($runTestEvidence->status() === 'failed')
                        <span class="text-danger">{{ __('Failed') }}</span>
                        @if ($runTestEvidence->summary() !== null)
                            <span class="tabular-nums">{{ $runTestEvidence->summary() }}</span>
                        @endif
                        <code class="break-all">{{ $runTestEvidence->command() }}</code>
                    @elseif ($runTestEvidence->status() === 'pending')
                        <span>{{ __('Running') }}</span>
                        <code class="break-all">{{ $runTestEvidence->command() }}</code>
                    @else
                        <span>{{ __('No test evidence') }}</span>
                    @endif
                </div>

                @foreach ($timeline as $entry)
                    @if ($entry['type'] === 'message')
                        <article
                            wire:key="{{ $entry['key'] }}"
                            class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 space-y-2.5 min-w-0"
                        >
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-2.5">
                                    <div class="size-7 rounded-lg bg-brand-tint text-accent-content flex items-center justify-center shrink-0">
                                        <flux:icon.sparkles class="size-4" aria-hidden="true" />
                                    </div>
                                    <span class="font-headline font-semibold text-sm text-ink">
                                        {{ $run->agent->label() }}
                                    </span>
                                </div>

                                @if ($entry['timestamp'])
                                    <span class="text-xs font-mono text-ink-subtle tabular-nums">{{ $entry['timestamp'] }}</span>
                                @endif
                            </div>

                            @if ($entry['isLong'] ?? false)
                                <div x-data="{ expanded: false }" class="space-y-2">
                                    <div class="relative">
                                        <p
                                            class="text-sm text-ink leading-relaxed whitespace-pre-wrap break-words"
                                            x-bind:class="expanded ? '' : 'max-h-60 overflow-hidden'"
                                        >{{ $entry['text'] }}</p>
                                        <div
                                            x-show="!expanded"
                                            aria-hidden="true"
                                            class="pointer-events-none absolute inset-x-0 bottom-0 h-12 bg-gradient-to-t from-surface-card to-transparent"
                                        ></div>
                                    </div>

                                    <button
                                        type="button"
                                        data-test="toggle-long-message"
                                        x-on:click="expanded = !expanded"
                                        x-bind:aria-expanded="expanded ? 'true' : 'false'"
                                        class="text-xs font-semibold text-accent-content hover:underline cursor-pointer rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                                        x-text="expanded ? @js(__('Show less')) : @js(__('Show more'))"
                                    >{{ __('Show more') }}</button>
                                </div>
                            @else
                                <p class="text-sm text-ink leading-relaxed whitespace-pre-wrap break-words">{{ $entry['text'] }}</p>
                            @endif
                        </article>
                    @elseif ($entry['type'] === 'thought')
                        <details
                            wire:key="{{ $entry['key'] }}"
                            data-thought-group="{{ $entry['groupNumber'] }}"
                            class="bg-surface-card rounded-xl border border-ghost px-4 py-3 min-w-0"
                        >
                            <summary class="flex items-center justify-between gap-3 text-xs font-medium text-ink-muted cursor-pointer list-none select-none">
                                <span class="inline-flex items-center gap-2">
                                    <flux:icon.light-bulb class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                                    <span class="font-semibold text-ink">{{ __('Thinking') }}</span>
                                    @if ($entry['chunks'] > 1)
                                        <span class="text-ink-subtle">· {{ trans_choice(':count note|:count notes', $entry['chunks'], ['count' => $entry['chunks']]) }}</span>
                                    @endif
                                </span>

                                <flux:icon.chevron-down class="size-4 text-ink-subtle shrink-0" aria-hidden="true" />
                            </summary>

                            <p class="mt-3 pt-3 border-t border-ghost text-sm text-ink-muted leading-relaxed whitespace-pre-wrap break-words">{{ $entry['text'] }}</p>
                        </details>
                    @elseif ($entry['type'] === 'tool_call')
                        <div
                            wire:key="{{ $entry['key'] }}"
                            data-tool-call-id="{{ $entry['toolCallId'] }}"
                            class="bg-surface-card rounded-xl border border-ghost px-4 py-3.5 flex flex-wrap items-center justify-between gap-3 min-w-0"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="size-8 rounded-lg bg-surface-low text-ink-muted flex items-center justify-center shrink-0">
                                    @if ($entry['kind'] === 'edit')
                                        <flux:icon.pencil-square class="size-4" aria-hidden="true" />
                                    @else
                                        <flux:icon.command-line class="size-4" aria-hidden="true" />
                                    @endif
                                </div>

                                <div class="min-w-0 space-y-0.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-medium text-ink break-words">{{ $entry['title'] }}</span>
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-surface-low text-ink-muted uppercase">
                                            {{ $entry['kind'] }}
                                        </span>
                                    </div>

                                    @if ($entry['kind'] === 'edit' && filled($entry['filePath']))
                                        <p class="font-mono text-xs text-ink-muted break-all">{{ $entry['filePath'] }}</p>
                                    @endif
                                </div>
                            </div>

                            <span @class([
                                'px-2.5 py-0.5 rounded-full text-xs font-medium shrink-0',
                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300' => $entry['statusKey'] === 'completed',
                                'bg-brand-tint text-brand-deep dark:bg-blue-950/60 dark:text-blue-300' => $entry['statusKey'] === 'in_progress',
                                'bg-danger-tint text-danger dark:bg-red-950/60 dark:text-red-300' => in_array($entry['statusKey'], ['failed', 'error'], true),
                                'bg-surface-low text-ink-muted' => ! in_array($entry['statusKey'], ['completed', 'in_progress', 'failed', 'error'], true),
                            ])>
                                {{ __($entry['statusLabel']) }}
                            </span>
                        </div>
                    @elseif ($entry['type'] === 'permission')
                        <div
                            wire:key="{{ $entry['key'] }}"
                            class="bg-surface-card rounded-xl border border-ghost px-4 py-3.5 flex flex-wrap items-center justify-between gap-3 min-w-0"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="size-8 rounded-lg bg-surface-low text-ink-muted flex items-center justify-center shrink-0">
                                    <flux:icon.shield-check class="size-4" aria-hidden="true" />
                                </div>

                                <div class="min-w-0 space-y-0.5">
                                    <p class="font-mono text-xs sm:text-sm text-ink break-all">{{ $entry['title'] }}</p>
                                    @if ($entry['timestamp'])
                                        <p class="text-[11px] text-ink-subtle tabular-nums">{{ $entry['timestamp'] }}</p>
                                    @endif
                                </div>
                            </div>

                            <span class="px-2.5 py-0.5 rounded-full border text-xs font-semibold shrink-0 {{ $entry['status']->badgeClasses() }}">
                                {{ __($entry['statusLabel']) }}
                            </span>
                        </div>
                    @elseif ($entry['type'] === 'reply')
                        <article
                            wire:key="{{ $entry['key'] }}"
                            data-test="run-reply-entry"
                            class="bg-brand-tint/40 rounded-2xl border border-brand/20 p-5 space-y-2 min-w-0"
                        >
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-2">
                                    <span class="font-headline font-semibold text-sm text-ink">
                                        {{ $entry['author'] }}
                                    </span>
                                    @if (! $entry['delivered'])
                                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-surface-card border border-ghost text-ink-muted">
                                            {{ __('Queued') }}
                                        </span>
                                    @endif
                                </div>

                                @if ($entry['timestamp'])
                                    <span class="text-xs font-mono text-ink-subtle tabular-nums">{{ $entry['timestamp'] }}</span>
                                @endif
                            </div>

                            <p class="text-sm text-ink leading-relaxed whitespace-pre-wrap break-words">{{ $entry['text'] }}</p>
                        </article>
                    @endif
                @endforeach
                <div x-ref="feedBottom" aria-hidden="true"></div>
                </div>

                {{-- Pending Command Approval Cards --}}
                @if ($pendingPermissions !== [])
                    <div data-test="sticky-pending-approvals" class="sticky bottom-4 z-20 space-y-3">
                        @foreach ($pendingPermissions as $permission)
                    @php
                        $expiresTimestamp = $permission->expires_at->timestamp;
                    @endphp
                    <div
                        wire:key="pending-permission-{{ $permission->id }}"
                        class="bg-surface-card rounded-2xl border border-amber-300/80 dark:border-amber-700/70 border-l-4 border-l-amber-500 shadow-ambient p-5 space-y-4 min-w-0"
                        x-data="{
                            copiedCommand: false,
                            expiresAt: {{ $expiresTimestamp }},
                            nowSeconds: Math.floor(Date.now() / 1000),
                            timer: null,
                            init() {
                                this.timer = setInterval(() => {
                                    this.nowSeconds = Math.floor(Date.now() / 1000);
                                }, 1000);
                            },
                            destroy() {
                                if (this.timer) clearInterval(this.timer);
                            },
                            remainingText() {
                                const remaining = Math.max(0, this.expiresAt - this.nowSeconds);
                                if (remaining === 0) return '00:00';
                                const mins = String(Math.floor(remaining / 60)).padStart(2, '0');
                                const secs = String(remaining % 60).padStart(2, '0');
                                return `${mins}:${secs}`;
                            },
                            async copyCommand() {
                                try {
                                    await navigator.clipboard.writeText(@js($permission->title));
                                    this.copiedCommand = true;
                                    setTimeout(() => this.copiedCommand = false, 2000);
                                } catch (e) {}
                            }
                        }"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <div class="size-8 rounded-lg bg-amber-100 dark:bg-amber-950/70 text-amber-700 dark:text-amber-300 flex items-center justify-center shrink-0">
                                    <flux:icon.command-line class="size-4" aria-hidden="true" />
                                </div>
                                <h2 class="font-headline font-semibold text-base text-ink">
                                    {{ __(':agent wants to run a command', ['agent' => $run->agent->label()]) }}
                                </h2>
                            </div>

                            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300 text-xs font-semibold">
                                <span class="size-1.5 rounded-full bg-amber-500" aria-hidden="true"></span>
                                {{ __(AgentRunStatus::AwaitingApproval->label()) }}
                            </span>
                        </div>

                        <div class="rounded-xl bg-zinc-900 dark:bg-zinc-950 text-zinc-100 px-4 py-3 flex items-center justify-between gap-3 min-w-0">
                            <code class="font-mono text-xs sm:text-sm overflow-x-auto whitespace-nowrap">{{ $permission->title }}</code>

                            <button
                                type="button"
                                x-on:click="copyCommand()"
                                aria-label="{{ __('Copy command') }}"
                                class="shrink-0 inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-zinc-300 hover:text-white hover:bg-zinc-800 transition-colors cursor-pointer"
                            >
                                <flux:icon x-show="!copiedCommand" name="clipboard-document" variant="micro" class="size-3.5" aria-hidden="true" />
                                <flux:icon x-show="copiedCommand" x-cloak name="check" variant="micro" class="size-3.5 text-emerald-400" aria-hidden="true" />
                            </button>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 text-xs text-ink-muted">
                            <span class="inline-flex items-center gap-1.5">
                                <flux:icon.shield-check class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                                {{ __('Runs on your computer inside the run\'s worktree.') }}
                            </span>

                            <span class="inline-flex items-center gap-1.5 font-medium tabular-nums">
                                <flux:icon.clock class="size-4 text-amber-600 dark:text-amber-400 shrink-0" aria-hidden="true" />
                                <span>
                                    {{ __('Auto-deny in') }}
                                    <span class="text-amber-700 dark:text-amber-300 font-semibold" x-text="remainingText()">
                                        {{ gmdate('i:s', (int) max(0, now()->diffInSeconds($permission->expires_at, false))) }}
                                    </span>
                                </span>
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
                            <flux:button
                                type="button"
                                variant="ghost"
                                wire:click="denyPermission({{ $permission->id }})"
                                data-test="deny-permission-{{ $permission->id }}"
                                class="max-md:min-h-11"
                            >
                                {{ __('Deny') }}
                            </flux:button>

                            <flux:button
                                type="button"
                                variant="primary"
                                icon="play"
                                wire:click="approvePermission({{ $permission->id }})"
                                data-test="allow-permission-{{ $permission->id }}"
                                class="max-md:min-h-11"
                            >
                                {{ __('Allow') }}
                            </flux:button>
                        </div>
                    </div>
                        @endforeach
                    </div>
                @endif

                {{-- Sticky Reply Box (shown only in WaitingForUser) --}}
                @if ($run->status === AgentRunStatus::WaitingForUser)
                    <div data-test="sticky-reply-box" class="sticky bottom-4 z-20">
                        <form
                            wire:submit="sendReply"
                            class="bg-surface-card rounded-2xl border border-ghost border-l-4 border-l-brand shadow-ambient p-4 space-y-2.5 min-w-0"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <label for="run-reply-input" class="block text-xs font-semibold text-ink">
                                    {{ __('Reply to the agent') }}
                                </label>
                                <span class="text-[11px] text-ink-muted">
                                    {{ __('Run stays open. Reply below to continue.') }}
                                </span>
                            </div>

                            <div class="flex flex-col sm:flex-row sm:items-end gap-2">
                                <div class="flex-1 min-w-0">
                                    <textarea
                                        id="run-reply-input"
                                        wire:model="replyBody"
                                        rows="2"
                                        placeholder="{{ __('Send follow-up instructions or clarify acceptance criteria...') }}"
                                        class="w-full min-w-0 px-3 py-2 bg-surface border border-ghost rounded-lg text-sm text-ink placeholder:text-ink-subtle focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20 resize-y"
                                    ></textarea>
                                </div>

                                <div class="flex flex-wrap items-center gap-2 shrink-0">
                                    <flux:button
                                        type="submit"
                                        variant="{{ $run->agent === AgentKind::OpenCode ? 'filled' : 'primary' }}"
                                        icon="paper-airplane"
                                        data-test="send-reply-button"
                                        class="shrink-0 max-md:min-h-11"
                                    >
                                        {{ __('Send') }}
                                    </flux:button>

                                    @if ($run->agent === AgentKind::OpenCode)
                                        <flux:button
                                            type="button"
                                            variant="primary"
                                            icon="play"
                                            wire:click="executePlan"
                                            data-test="execute-plan-button"
                                            class="shrink-0 max-md:min-h-11"
                                        >
                                            {{ __('Execute the plan') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </div>

                            <flux:error name="replyBody" />
                        </form>
                    </div>
                @endif
                </div>
            @else
                <div id="run-diff-panel" class="space-y-4 min-w-0">
                {{-- Diff Tab --}}
                @if ($diff['isTruncated'])
                    <flux:callout variant="warning" icon="exclamation-triangle" inline>
                        <flux:callout.text>
                            {{ __('The unified diff was truncated at 256 KB. Inspect the full diff locally in your run worktree.') }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if (! $diff['hasDiff'])
                    <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-8 text-center">
                        <p class="text-sm text-ink-muted">
                            {{ __('No diff recorded for this run yet.') }}
                        </p>
                    </div>
                @else
                    <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient overflow-hidden">
                        <div class="overflow-x-auto font-mono text-xs leading-5 py-3">
                            @foreach ($diff['lines'] as $lineIndex => $line)
                                <div
                                    wire:key="diff-line-{{ $lineIndex }}"
                                    @class([
                                        'px-4 whitespace-pre',
                                        'bg-emerald-50/80 dark:bg-emerald-950/35 text-emerald-800 dark:text-emerald-300' => $line['type'] === 'add',
                                        'bg-red-50/80 dark:bg-red-950/35 text-red-800 dark:text-red-300' => $line['type'] === 'remove',
                                        'bg-brand-tint/50 dark:bg-surface-high text-brand-deep dark:text-blue-300' => $line['type'] === 'hunk',
                                        'text-ink-muted font-semibold bg-surface-low/60 dark:bg-surface-low' => $line['type'] === 'header',
                                        'text-ink' => $line['type'] === 'context',
                                    ])
                                >{{ $line['content'] === '' ? ' ' : $line['content'] }}</div>
                            @endforeach
                        </div>
                    </div>
                @endif
                </div>
            @endif
        </section>

        {{-- Right Sidebar Cards --}}
        <aside class="lg:col-span-4 space-y-5 min-w-0">
            @if ($run->status === AgentRunStatus::Failed && filled($run->failure_reason))
                <div class="bg-danger-tint/70 dark:bg-red-950/40 rounded-2xl border border-red-200 dark:border-red-900 p-5 space-y-2">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-danger dark:text-red-300">
                        {{ __('Failure reason') }}
                    </h2>
                    <p class="text-sm text-ink whitespace-pre-wrap break-words">{{ $run->failure_reason }}</p>
                </div>
            @endif

            {{-- Criteria Card --}}
            <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 space-y-4 min-w-0" data-test="run-criteria">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                    {{ __('Criterios de aceptación') }}
                </h2>

                @if ($criteria === [])
                    <p class="text-sm text-ink-muted">{{ __('Esta tarea no tiene criterios') }}</p>
                @else
                    <ul class="space-y-3">
                        @foreach ($criteria as $criterion)
                            @php($criterionStatus = \App\Enums\CriterionCoverageStatus::tryFrom($criterion['status']) ?? \App\Enums\CriterionCoverageStatus::NoEvidence)
                            <li class="space-y-1.5 min-w-0" data-criterion-status="{{ $criterionStatus->value }}">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="text-sm text-ink break-words min-w-0">{{ $criterion['text'] }}</span>
                                    <span class="shrink-0 px-2 py-0.5 rounded-full border text-xs font-medium {{ $criterionStatus->badgeClasses() }}">
                                        {{ $criterionStatus->label() }}
                                    </span>
                                </div>
                                @foreach ($criterion['evidence'] as $evidence)
                                    <code class="block text-xs text-ink-muted break-all">{{ $evidence }}</code>
                                @endforeach
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Plan Card --}}
            <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 space-y-4 min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                        {{ __('Plan') }}
                    </h2>

                    @if ($plan['steps'] !== [])
                        <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-surface-high text-ink-muted tabular-nums">
                            {{ count($plan['steps']) }}
                        </span>
                    @endif
                </div>

                @if ($plan['warning'] !== null)
                    <flux:callout variant="warning" icon="exclamation-triangle" inline data-test="run-plan-warning">
                        <flux:callout.text>
                            {{ $plan['warning'] }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if ($plan['steps'] === [] && $plan['extras'] === [])
                    <p class="text-sm text-ink-muted">
                        {{ __('No steps for this task yet.') }}
                    </p>
                @else
                    @if ($plan['steps'] !== [])
                        <ol aria-label="{{ __('Plan steps') }}" class="space-y-2">
                            @foreach ($plan['steps'] as $step)
                                <li
                                    wire:key="run-plan-step-{{ $step['id'] }}"
                                    class="flex items-start justify-between gap-2.5 p-2.5 rounded-lg bg-surface-low/60 min-w-0"
                                >
                                    <div class="flex items-start gap-2 min-w-0 flex-1">
                                        <span class="w-4 text-xs font-mono font-medium text-ink-muted tabular-nums shrink-0 pt-0.5">
                                            {{ $loop->iteration }}
                                        </span>
                                        <span class="text-sm font-medium text-ink min-w-0 break-words">
                                            {{ $step['title'] }}
                                        </span>
                                    </div>

                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-medium shrink-0 {{ $step['status']->chipClasses() }}">
                                        @if ($step['status'] === TaskStepStatus::Running)
                                            <span class="size-1.5 rounded-full bg-brand shrink-0" aria-hidden="true"></span>
                                        @elseif ($step['status'] === TaskStepStatus::Done)
                                            <flux:icon name="check" class="size-3 shrink-0" aria-hidden="true" />
                                        @endif
                                        <span>{{ __($step['status']->label()) }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    @endif

                    @if ($plan['extras'] !== [])
                        <ul aria-label="{{ __('Extra plan items') }}" class="space-y-2">
                            @foreach ($plan['extras'] as $extraIndex => $extra)
                                <li
                                    wire:key="run-plan-extra-{{ $extraIndex }}"
                                    class="flex items-start justify-between gap-2.5 p-2.5 rounded-lg bg-surface-low/60 min-w-0"
                                >
                                    <div class="min-w-0 flex-1 space-y-1">
                                        <span class="text-sm text-ink block min-w-0 break-words">
                                            {{ $extra['content'] }}
                                        </span>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-surface-high text-ink-muted">
                                            {{ __('Extra') }}
                                        </span>
                                    </div>

                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-medium shrink-0 {{ $extra['status']->chipClasses() }}">
                                        @if ($extra['status'] === TaskStepStatus::Running)
                                            <span class="size-1.5 rounded-full bg-brand shrink-0" aria-hidden="true"></span>
                                        @elseif ($extra['status'] === TaskStepStatus::Done)
                                            <flux:icon name="check" class="size-3 shrink-0" aria-hidden="true" />
                                        @endif
                                        <span>{{ __($extra['status']->label()) }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </div>

            {{-- Changes Card --}}
            <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 space-y-4 min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                        {{ __('Changes') }}
                    </h2>

                    @if ($diffStat !== null || $diff['files'] !== [])
                        <span class="text-xs font-mono text-ink-muted tabular-nums">
                            {{ trans_choice(':count file|:count files', $diffFilesCount, ['count' => $diffFilesCount]) }}
                            · <span class="text-emerald-600 dark:text-emerald-400">+{{ $diffInsertions }}</span>
                            <span class="text-red-600 dark:text-red-400">-{{ $diffDeletions }}</span>
                        </span>
                    @endif
                </div>

                @if ($risks !== [])
                    <div class="rounded-xl border border-amber-300/60 bg-amber-50 dark:bg-amber-950/30 p-3 space-y-2 min-w-0" data-test="run-risk">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-amber-800 dark:text-amber-300">
                            {{ __('Review these first') }}
                        </h3>
                        <ul class="space-y-2">
                            @foreach ($risks as $categoryValue => $riskFiles)
                                <li class="min-w-0" data-risk-category="{{ $categoryValue }}">
                                    <span class="text-sm font-medium text-ink">{{ \App\Enums\PlanRiskCategory::from($categoryValue)->label() }}</span>
                                    @foreach ($riskFiles as $riskFile)
                                        <code class="block text-xs text-ink-muted break-all">{{ $riskFile }}</code>
                                    @endforeach
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($diff['files'] === [])
                    <p class="text-sm text-ink-muted">
                        {{ __('No file changes recorded yet.') }}
                    </p>
                @else
                    <ul class="space-y-2">
                        @foreach ($diff['files'] as $file)
                            <li wire:key="changed-file-{{ $file['path'] }}" class="flex items-center justify-between gap-2 text-xs min-w-0">
                                <span class="font-mono text-ink truncate">{{ $file['path'] }}</span>
                                <span class="font-mono shrink-0 tabular-nums">
                                    <span class="text-emerald-600 dark:text-emerald-400">+{{ $file['insertions'] }}</span>
                                    <span class="text-red-600 dark:text-red-400 ml-1">-{{ $file['deletions'] }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Usage Card --}}
            <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 space-y-2 min-w-0">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                    {{ __('Usage') }}
                </h2>

                <div>
                    <div class="font-headline font-bold text-3xl text-ink tabular-nums">
                        {{ $viewData['totalTokens'] !== null ? number_format($viewData['totalTokens']) : '—' }}
                    </div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-ink-muted mt-0.5">
                        {{ __('Total tokens') }}
                    </p>
                </div>
            </div>

            {{-- Branch Card --}}
            <div
                class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-5 space-y-3 min-w-0"
                x-data="{
                    copiedCheckout: false,
                    timer: null,
                    async copyCheckout() {
                        clearTimeout(this.timer);
                        try {
                            await navigator.clipboard.writeText(@js($checkoutCommand));
                            this.copiedCheckout = true;
                            this.timer = setTimeout(() => this.copiedCheckout = false, 2000);
                        } catch (e) {}
                    }
                }"
            >
                <h2 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                    {{ __('Branch') }}
                </h2>

                <p class="text-sm text-ink-muted">
                    {{ __('Review and merge changes locally on your computer:') }}
                </p>

                <div class="rounded-xl bg-zinc-900 dark:bg-zinc-950 text-zinc-100 px-3.5 py-2.5 flex items-center justify-between gap-2 min-w-0">
                    <code class="font-mono text-xs overflow-x-auto whitespace-nowrap">{{ $checkoutCommand }}</code>

                    <button
                        type="button"
                        x-on:click="copyCheckout()"
                        aria-label="{{ __('Copy checkout command') }}"
                        class="shrink-0 inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-zinc-300 hover:text-white hover:bg-zinc-800 transition-colors cursor-pointer"
                    >
                        <flux:icon x-show="!copiedCheckout" name="clipboard-document" variant="micro" class="size-3.5" aria-hidden="true" />
                        <flux:icon x-show="copiedCheckout" x-cloak name="check" variant="micro" class="size-3.5 text-emerald-400" aria-hidden="true" />
                    </button>
                </div>
            </div>
        </aside>
    </div>

    {{-- Cancel Confirmation Modal --}}
    @if ($run->isActive() && ! $run->isCancelRequested())
        <flux:modal :name="$cancelModalName" class="w-[calc(100vw-2rem)] max-w-md border-t-4 border-t-brand">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Cancel agent run?') }}</flux:heading>
                    <flux:text class="mt-2">
                        {{ __('This will ask your companion to stop :agent on branch :branch.', ['agent' => $run->agent->label(), 'branch' => $run->branch_name]) }}
                    </flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost" class="max-md:min-h-11">
                            {{ __('Keep running') }}
                        </flux:button>
                    </flux:modal.close>

                    <flux:button
                        type="button"
                        variant="danger"
                        wire:click="cancelRun"
                        data-test="confirm-cancel-run-button"
                        class="max-md:min-h-11"
                    >
                        {{ __('Cancel run') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
