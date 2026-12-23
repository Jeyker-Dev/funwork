<?php

use App\Enums\AgentKind;
use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\Project;
use App\Support\AgentRunPresenter;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts.app')]
#[Title('Runs')]
class extends Component
{
    /**
     * @var list<string>
     */
    private const array FILTERABLE_STATUSES = [
        AgentRunStatus::AwaitingApproval->value,
        AgentRunStatus::WaitingForUser->value,
        AgentRunStatus::Running->value,
        AgentRunStatus::Completed->value,
        AgentRunStatus::Failed->value,
        AgentRunStatus::Cancelled->value,
        AgentRunStatus::ClosedForInactivity->value,
    ];

    /**
     * @var list<AgentRunStatus>
     */
    private const array COUNT_LINE_STATUSES = [
        AgentRunStatus::AwaitingApproval,
        AgentRunStatus::WaitingForUser,
        AgentRunStatus::Running,
        AgentRunStatus::Pending,
        AgentRunStatus::Completed,
        AgentRunStatus::Failed,
        AgentRunStatus::Cancelled,
        AgentRunStatus::ClosedForInactivity,
    ];

    #[Locked]
    public int $projectId;

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(as: 'agent', except: '')]
    public string $agentFilter = '';

    public function mount(Project $project): void
    {
        $this->authorize('view', $project);

        $this->projectId = $project->id;
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->findOrFail($this->projectId);
    }

    public function selectStatus(string $status = ''): void
    {
        if ($status === '' || in_array($status, self::FILTERABLE_STATUSES, true)) {
            $this->statusFilter = $status;
        }
    }

    public function clearFilters(): void
    {
        $this->statusFilter = '';
        $this->agentFilter = '';
    }

    /**
     * @return array<string, mixed>
     */
    public function with(AgentRunPresenter $presenter): array
    {
        $project = $this->project;

        $countsByStatus = AgentRun::query()
            ->where('project_id', $project->id)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $totalRunsCount = (int) $countsByStatus->sum();
        $countSummary = $this->buildCountSummary($countsByStatus);
        $availableAgents = $this->availableAgentsForProject($project->id);
        $runs = $this->loadFilteredRuns($project->id, $presenter);

        return [
            'project' => $project,
            'totalRunsCount' => $totalRunsCount,
            'countSummary' => $countSummary,
            'statusChips' => $this->statusChips(),
            'availableAgents' => $availableAgents,
            'runs' => $runs,
        ];
    }

    /**
     * @param  Collection<string, int|string>  $countsByStatus
     */
    private function buildCountSummary(Collection $countsByStatus): string
    {
        return collect(self::COUNT_LINE_STATUSES)
            ->map(function (AgentRunStatus $status) use ($countsByStatus): ?string {
                $count = (int) $countsByStatus->get($status->value, 0);

                return $count > 0 ? $count.' '.strtolower($status->label()) : null;
            })
            ->filter()
            ->implode(' · ');
    }

    /**
     * @return list<AgentKind>
     */
    private function availableAgentsForProject(int $projectId): array
    {
        return AgentRun::query()
            ->where('project_id', $projectId)
            ->select('agent')
            ->distinct()
            ->pluck('agent')
            ->map(static fn (AgentKind|string $agent): ?AgentKind => $agent instanceof AgentKind
                ? $agent
                : AgentKind::tryFrom($agent))
            ->filter()
            ->unique(static fn (AgentKind $agent): string => $agent->value)
            ->sortBy(static fn (AgentKind $agent): string => $agent->label())
            ->values()
            ->all();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusChips(): array
    {
        $chips = [
            ['value' => '', 'label' => 'All'],
        ];

        foreach (self::FILTERABLE_STATUSES as $statusValue) {
            $status = AgentRunStatus::from($statusValue);
            $chips[] = [
                'value' => $status->value,
                'label' => $status->label(),
            ];
        }

        return $chips;
    }

    /**
     * @return Collection<int, array{run: AgentRun, summary: array<string, mixed>}>
     */
    private function loadFilteredRuns(int $projectId, AgentRunPresenter $presenter): Collection
    {
        $query = AgentRun::query()
            ->where('project_id', $projectId)
            ->with([
                'task:id,project_id,title',
                'events' => static fn ($eventQuery) => $eventQuery
                    ->whereIn('type', ['tool_call', 'tool_call_update'])
                    ->select(['id', 'agent_run_id', 'sequence', 'type', 'payload']),
            ]);

        if (in_array($this->statusFilter, self::FILTERABLE_STATUSES, true)) {
            $query->where('status', $this->statusFilter);
        }

        $selectedAgent = AgentKind::tryFrom($this->agentFilter);
        if ($selectedAgent !== null) {
            $query->where('agent', $selectedAgent->value);
        }

        return $query
            ->orderByRaw(
                'CASE status WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END ASC',
                [
                    AgentRunStatus::AwaitingApproval->value,
                    AgentRunStatus::WaitingForUser->value,
                    AgentRunStatus::Running->value,
                ]
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (AgentRun $run): array => [
                'run' => $run,
                'summary' => $presenter->listSummary($run),
            ]);
    }
};
?>

<div class="max-w-5xl mx-auto w-full py-2 sm:py-4 space-y-6 min-w-0">
    <header class="space-y-1 min-w-0">
        <h1 class="font-headline font-bold text-2xl sm:text-3xl tracking-tight text-ink">
            {{ __('Runs') }}
        </h1>
        <p class="text-sm text-ink-muted">
            {{ __('To start a run, discuss the task in Ask first.') }}
            <a
                href="{{ route('project.ask', ['project' => $project]) }}"
                wire:navigate
                class="text-accent-content font-medium hover:underline ml-1 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
            >{{ __('Go to Ask') }}</a>
        </p>
    </header>

    @if ($totalRunsCount === 0)
        <div class="bg-surface-card rounded-2xl border border-ghost shadow-ambient text-center px-6 py-14 flex flex-col items-center gap-3">
            <div class="size-11 rounded-xl bg-surface-low border border-ghost flex items-center justify-center text-ink-muted">
                <flux:icon.play-circle class="size-6" aria-hidden="true" />
            </div>

            <div class="space-y-1 max-w-md">
                <h2 class="font-headline font-bold text-base text-ink">
                    {{ __('No runs yet') }}
                </h2>
                <p class="text-sm text-ink-muted">
                    {{ __('Runs start from a task. Discuss a task in Ask, then start a run with the brief you confirm.') }}
                </p>
            </div>

            <flux:button
                variant="primary"
                :href="route('project.tasks', ['project' => $project])"
                wire:navigate
                class="mt-1 max-md:min-h-11"
            >
                {{ __('Go to Tasks') }}
            </flux:button>
        </div>
    @else
        <section class="space-y-3 min-w-0">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-headline font-semibold text-sm text-ink">
                    {{ __('Project runs') }}
                </h2>
                @if ($countSummary !== '')
                    <span data-test="runs-count-summary" class="text-xs font-mono text-ink-muted tabular-nums">
                        {{ $countSummary }}
                    </span>
                @endif
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                <div
                    role="group"
                    aria-label="{{ __('Filter runs by status') }}"
                    class="flex flex-wrap items-center gap-1.5 min-w-0 flex-1"
                >
                    @foreach ($statusChips as $chip)
                        @php
                            $isActive = $statusFilter === $chip['value'];
                            $chipKey = $chip['value'] === '' ? 'all' : $chip['value'];
                        @endphp
                        <button
                            type="button"
                            wire:key="run-status-chip-{{ $chipKey }}"
                            data-status-chip="{{ $chipKey }}"
                            wire:click="selectStatus('{{ $chip['value'] }}')"
                            aria-pressed="{{ $isActive ? 'true' : 'false' }}"
                            @class([
                                'inline-flex items-center px-3 py-1.5 max-md:min-h-11 rounded-full border text-xs shrink-0 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand',
                                'bg-brand-tint border-brand/25 text-brand-deep dark:text-blue-300 font-semibold' => $isActive,
                                'bg-surface-card border-ghost text-ink-muted hover:text-ink font-medium' => ! $isActive,
                            ])
                        >
                            {{ __($chip['label']) }}
                        </button>
                    @endforeach
                </div>

                <div class="flex items-center gap-2 shrink-0 self-start sm:self-auto">
                    <label for="filter-agent-select" class="text-xs font-medium text-ink-muted">
                        {{ __('Agent') }}
                    </label>
                    <select
                        id="filter-agent-select"
                        wire:model.live="agentFilter"
                        class="px-2.5 py-2.5 md:py-1.5 bg-surface-card border border-ghost rounded-lg text-xs font-medium text-ink focus:outline-none focus:border-brand focus:ring-2 focus:ring-brand/20"
                    >
                        <option value="">{{ __('All agents') }}</option>
                        @foreach ($availableAgents as $agentKind)
                            <option value="{{ $agentKind->value }}">{{ $agentKind->label() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="bg-surface-card border border-ghost rounded-2xl shadow-ambient divide-y divide-ghost overflow-hidden">
                @if ($runs->isEmpty())
                    <div role="status" aria-live="polite" class="w-full px-6 py-10 flex flex-col items-center text-center gap-3">
                        <p class="text-sm font-medium text-ink">
                            {{ __('No runs match this filter.') }}
                        </p>
                        <flux:button
                            type="button"
                            variant="outline"
                            size="sm"
                            wire:click="clearFilters"
                            class="max-md:min-h-11 bg-surface-card! border-ghost!"
                        >
                            {{ __('Clear filters') }}
                        </flux:button>
                    </div>
                @else
                    @foreach ($runs as $entry)
                        @php
                            /** @var AgentRun $run */
                            $run = $entry['run'];
                            $summary = $entry['summary'];
                            $taskTitle = $run->task?->title ?? __('Untitled task');
                            $needsAttention = in_array($run->status, [
                                AgentRunStatus::AwaitingApproval,
                                AgentRunStatus::WaitingForUser,
                            ], true);
                            $showStatusDot = $needsAttention || $run->status === AgentRunStatus::Running;
                        @endphp
                        <a
                            wire:key="project-run-row-{{ $run->id }}"
                            data-run-row="{{ $run->id }}"
                            href="{{ route('show.agent-run', ['project' => $project, 'task' => $run->task_id, 'run' => $run]) }}"
                            wire:navigate
                            aria-label="{{ $taskTitle }}, {{ __($summary['statusLabel']) }}"
                            @class([
                                'relative flex items-center justify-between gap-4 px-4 py-3.5 transition-colors min-w-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand',
                                'bg-brand-tint/40 hover:bg-brand-tint/70' => $needsAttention,
                                'hover:bg-surface-low/60' => ! $needsAttention,
                            ])
                        >
                            @if ($needsAttention)
                                <span aria-hidden="true" class="absolute left-0 top-0 bottom-0 w-1 bg-brand"></span>
                            @endif

                            <div @class(['min-w-0 space-y-1 flex-1', 'pl-1' => $needsAttention])>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="font-headline font-semibold text-sm text-ink break-words">
                                        {{ $taskTitle }}
                                    </span>

                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full border text-[11px] font-semibold {{ $run->status->badgeClasses() }}">
                                        @if ($showStatusDot)
                                            <span class="size-1.5 rounded-full shrink-0 {{ $run->status->dotClasses() }}" aria-hidden="true"></span>
                                        @endif
                                        <span>{{ __($summary['statusLabel']) }}</span>
                                    </span>
                                </div>

                                @if ($summary['duration'] !== null)
                                    <div class="sm:hidden text-xs font-mono text-ink-muted tabular-nums">
                                        {{ $summary['duration'] }}
                                    </div>
                                @endif

                                <div class="flex items-center gap-x-3 gap-y-1.5 flex-wrap text-xs text-ink-muted min-w-0">
                                    <span class="inline-flex items-center gap-1 font-medium text-ink">
                                        <flux:icon.cpu-chip class="size-3.5 text-accent-content shrink-0" aria-hidden="true" />
                                        <span>{{ $run->agent->label() }}</span>
                                    </span>

                                    @if (filled($run->branch_name))
                                        <span class="font-mono text-[11px] text-ink bg-surface-low border border-ghost px-1.5 py-0.5 rounded break-all">
                                            {{ $run->branch_name }}
                                        </span>
                                    @endif

                                    @if ($summary['commandsCount'] > 0)
                                        <span class="font-mono tabular-nums">
                                            {{ trans_choice(':count command|:count commands', $summary['commandsCount'], ['count' => $summary['commandsCount']]) }}
                                        </span>
                                    @endif

                                    @if ($summary['filesChangedCount'] !== null)
                                        <span class="font-mono tabular-nums">
                                            {{ trans_choice(':count file changed|:count files changed', $summary['filesChangedCount'], ['count' => $summary['filesChangedCount']]) }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <div class="flex items-center gap-3 shrink-0">
                                @if ($summary['duration'] !== null)
                                    <span class="hidden sm:inline text-xs font-mono text-ink-muted tabular-nums">
                                        {{ $summary['duration'] }}
                                    </span>
                                @endif
                                <flux:icon.chevron-right class="size-4 text-ink-muted" aria-hidden="true" />
                            </div>
                        </a>
                    @endforeach
                @endif
            </div>
        </section>
    @endif
</div>
