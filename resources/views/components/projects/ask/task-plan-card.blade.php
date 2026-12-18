@props([
    'task',
    'project',
])

@php
    $steps = $task->steps;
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

        <a
            href="{{ route('project.tasks', ['project' => $project, 'task' => $task->id]) }}"
            wire:navigate
            class="inline-flex items-center gap-1 py-1 max-md:min-h-11 text-xs font-medium text-accent-content hover:underline rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
        >
            <span>{{ __('Open task') }}</span>
        </a>
    </div>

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
                    <li
                        wire:key="ask-task-plan-step-{{ $step->id }}"
                        class="flex items-start justify-between gap-2.5 p-2.5 rounded-lg bg-surface-card border border-ghost min-w-0"
                    >
                        <div class="flex items-start gap-2 min-w-0 flex-1">
                            <span class="w-4 text-xs font-mono font-medium text-ink-muted tabular-nums shrink-0 pt-0.5">
                                {{ $loop->iteration }}
                            </span>
                            <span class="text-sm font-medium text-ink min-w-0 break-words">
                                {{ $step->title }}
                            </span>
                        </div>

                        <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-medium shrink-0 {{ $step->status->chipClasses() }}">
                            @if ($step->status === \App\Enums\TaskStepStatus::Running)
                                <span class="size-1.5 rounded-full bg-brand shrink-0" aria-hidden="true"></span>
                            @elseif ($step->status === \App\Enums\TaskStepStatus::Done)
                                <flux:icon name="check" class="size-3 shrink-0" aria-hidden="true" />
                            @endif
                            <span>{{ __($step->status->label()) }}</span>
                        </span>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</section>
