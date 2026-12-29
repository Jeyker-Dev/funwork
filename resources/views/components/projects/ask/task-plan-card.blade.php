@props([
    'task',
    'project',
    'changedStepIds' => [],
    'riskCategory' => 'none',
    'riskAcknowledged' => false,
])

@php
    $steps = $task->steps;
    $selectedRisk = \App\Enums\PlanRiskCategory::tryFrom($riskCategory) ?? \App\Enums\PlanRiskCategory::None;
    $needsAcknowledgement = $selectedRisk->requiresAcknowledgement();
@endphp

<section
    data-test="ask-task-plan-card"
    aria-labelledby="ask-task-plan-heading"
    class="rounded-2xl border border-ghost bg-surface-low/60 dark:bg-surface-low p-4 sm:p-5 space-y-4 min-w-0"
>
    <div class="flex flex-wrap items-center justify-between gap-2 min-w-0">
        <div class="flex items-center gap-2 min-w-0">
            <div class="size-7 rounded-lg bg-brand-tint text-accent-content flex items-center justify-center shrink-0" aria-hidden="true">
                <flux:icon.clipboard-document-list variant="micro" class="size-4" />
            </div>

            <h2 id="ask-task-plan-heading" class="font-headline font-semibold text-sm text-ink">
                {{ __('Task plan') }}
            </h2>
        </div>

        <div class="flex items-center gap-2 min-w-0">
            @if ($task->hasConfirmedPlan())
                <span data-test="ask-task-plan-confirmed" class="px-2 py-0.5 rounded-full text-xs font-medium bg-surface-high text-ink-muted">
                    {{ __('Plan confirmed') }}
                </span>
                <flux:modal.trigger :name="'run-with-agent-'.$task->id">
                    <flux:button size="sm" variant="primary" data-test="ask-start-run">
                        {{ __('Start run') }}
                    </flux:button>
                </flux:modal.trigger>
            @elseif ($steps->isNotEmpty())
                @if ($needsAcknowledgement && ! $riskAcknowledged)
                    <flux:button size="sm" wire:click="acknowledgePlanRisk" data-test="ask-acknowledge-plan-risk">
                        {{ __('Acknowledge risk') }}
                    </flux:button>
                @else
                    <flux:button size="sm" variant="primary" wire:click="confirmTaskPlan" data-test="ask-confirm-plan">
                        {{ __('Confirm plan') }}
                    </flux:button>
                @endif
            @endif

            <a
            href="{{ route('project.tasks', ['project' => $project, 'task' => $task->id]) }}"
            wire:navigate
            class="inline-flex items-center gap-1 py-1 max-md:min-h-11 text-xs font-medium text-accent-content hover:underline rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
        >
            <span>{{ __('Open task') }}</span>
        </a>
        </div>
    </div>

    @if (! $task->hasConfirmedPlan() && $steps->isNotEmpty())
        <div class="space-y-2 min-w-0">
            <flux:select wire:model.live="planRiskCategory" size="sm" :label="__('Risk category')" data-test="ask-plan-risk-category">
                @foreach (\App\Enums\PlanRiskCategory::cases() as $category)
                    <flux:select.option :value="$category->value">{{ __($category->label()) }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($needsAcknowledgement)
                <p data-test="ask-plan-risk-reason" class="text-sm text-ink-muted">
                    {{ __('This plan needs review before confirming: :reason.', ['reason' => __($selectedRisk->label())]) }}
                    @if ($riskAcknowledged)
                        <span data-test="ask-plan-risk-acknowledged" class="font-medium text-ink">{{ __('Risk acknowledged.') }}</span>
                    @endif
                </p>
            @endif
        </div>
    @endif

    <div class="space-y-2 min-w-0">
        <h3 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
            {{ __('Acceptance criteria') }}
        </h3>

        @if (filled($task->description))
            <div
                data-test="ask-task-acceptance-criteria"
                class="rounded-xl border border-ghost bg-surface-card px-4 py-3 markdown-content text-sm leading-relaxed min-w-0 max-w-full overflow-hidden"
            >
                {{ $task->description_html }}
            </div>
        @else
            <p data-test="ask-task-acceptance-criteria-empty" class="text-sm text-ink-muted">
                {{ __('No acceptance criteria yet.') }}
            </p>
        @endif
    </div>

    <div class="space-y-2 min-w-0">
        <div class="flex items-center justify-between gap-2">
            <h3 class="text-xs font-semibold uppercase tracking-wider text-ink-muted">
                {{ __('Steps') }}
            </h3>
            <span class="px-2 py-0.5 rounded-full text-xs font-medium bg-surface-high text-ink-muted tabular-nums">
                {{ $steps->count() }}
            </span>
        </div>

        @if ($steps->isEmpty())
            <p data-test="ask-task-steps-empty" class="text-sm text-ink-muted">
                {{ __('No steps yet.') }}
            </p>
        @else
            <ol data-test="ask-task-steps-list" aria-label="{{ __('Steps') }}" class="space-y-2">
                @foreach ($steps as $step)
                    @php
                        $isChanged = in_array($step->id, $changedStepIds, true);
                    @endphp
                    <li
                        wire:key="ask-task-plan-step-{{ $step->id }}"
                        class="flex items-start justify-between gap-2.5 p-2.5 rounded-lg border min-w-0 {{ $isChanged ? 'bg-amber-50/50 border-amber-200 dark:bg-amber-950/25 dark:border-amber-800/70' : 'bg-surface-card border-ghost' }}"
                    >
                        <div class="flex items-start gap-2 min-w-0 flex-1">
                            <span class="w-4 text-xs font-mono font-medium text-ink-muted tabular-nums shrink-0 pt-0.5">
                                {{ $loop->iteration }}
                            </span>
                            <span class="text-sm font-medium text-ink min-w-0 break-words">
                                {{ $step->title }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center justify-end gap-1.5 shrink-0">
                            @if ($isChanged)
                                <span
                                    data-test="ask-step-changed-{{ $step->id }}"
                                    class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium bg-amber-50 border border-amber-200 text-amber-800 dark:bg-amber-950/50 dark:border-amber-800 dark:text-amber-300 shrink-0"
                                >
                                    <flux:icon.pencil-square variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    <span>{{ __('Changed') }}</span>
                                </span>
                            @endif

                            <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-medium shrink-0 {{ $step->status->chipClasses() }}">
                                @if ($step->status === \App\Enums\TaskStepStatus::Running)
                                    <span class="size-1.5 rounded-full bg-brand shrink-0" aria-hidden="true"></span>
                                @elseif ($step->status === \App\Enums\TaskStepStatus::Done)
                                    <flux:icon name="check" class="size-3 shrink-0" aria-hidden="true" />
                                @endif
                                <span>{{ __($step->status->label()) }}</span>
                            </span>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</section>
