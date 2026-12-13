@props([
    'brief',
    'citedMessages',
])

<section
    data-test="run-brief-card"
    aria-labelledby="run-brief-heading"
    class="rounded-2xl border border-ghost bg-surface-low/60 dark:bg-surface-low p-4 sm:p-5 space-y-3.5 min-w-0"
>
    <div class="flex flex-wrap items-center justify-between gap-2 min-w-0">
        <div class="flex items-center gap-2 min-w-0">
            <div class="size-7 rounded-lg bg-brand-tint text-accent-content flex items-center justify-center shrink-0" aria-hidden="true">
                <flux:icon.document-text variant="micro" class="size-4" />
            </div>

            <h2 id="run-brief-heading" class="font-headline font-semibold text-sm text-ink">
                {{ __('Run brief') }}
            </h2>

            @if ($brief !== null)
                @if ($brief->isPendingGeneration())
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-ghost bg-surface-card text-[11px] font-medium text-ink-muted">
                        {{ __('Generating') }}
                    </span>
                @elseif ($brief->status->isFailed())
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-red-200 bg-red-50 text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300 text-[11px] font-semibold">
                        {{ __('Failed') }}
                    </span>
                @elseif ($brief->status->isConfirmed())
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300 text-[11px] font-semibold">
                        {{ __('Confirmed') }}
                    </span>
                @else
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-ghost bg-surface-card text-[11px] font-medium text-ink-muted">
                        {{ __('Draft') }}
                    </span>
                @endif
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($brief === null || $brief->status->isFailed())
                <flux:button
                    type="button"
                    size="sm"
                    variant="outline"
                    icon="sparkles"
                    wire:click="requestRunBriefDraft"
                    data-test="generate-run-brief-button"
                    class="max-md:min-h-11"
                >
                    {{ $brief?->status->isFailed() ? __('Try again') : __('Generate brief') }}
                </flux:button>
            @elseif ($brief->status->isConfirmed())
                <flux:button
                    type="button"
                    size="sm"
                    variant="ghost"
                    icon="pencil"
                    wire:click="reviseRunBrief"
                    data-test="revise-run-brief-button"
                    class="max-md:min-h-11"
                >
                    {{ __('Edit as new draft') }}
                </flux:button>

                <flux:button
                    type="button"
                    size="sm"
                    variant="ghost"
                    icon="arrow-path"
                    wire:click="requestRunBriefDraft"
                    data-test="regenerate-run-brief-button"
                    class="max-md:min-h-11"
                >
                    {{ __('Regenerate') }}
                </flux:button>
            @elseif (! $brief->isPendingGeneration())
                <flux:button
                    type="button"
                    size="sm"
                    variant="ghost"
                    icon="arrow-path"
                    wire:click="requestRunBriefDraft"
                    data-test="regenerate-run-brief-button"
                    class="max-md:min-h-11"
                >
                    {{ __('Regenerate') }}
                </flux:button>
            @endif
        </div>
    </div>

    @if ($brief === null)
        <p class="text-sm text-ink-muted">
            {{ __('Generate a brief from the decisions in this conversation before starting a run.') }}
        </p>
        <flux:error name="runBrief" />
    @elseif ($brief->isPendingGeneration())
        <div role="status" data-test="run-brief-loading" class="inline-flex items-center gap-2.5 py-2 text-sm text-ink-muted">
            <span class="inline-flex items-center gap-1" aria-hidden="true">
                <span class="size-1.5 rounded-full bg-brand animate-bounce motion-reduce:animate-none"></span>
                <span class="size-1.5 rounded-full bg-brand animate-bounce [animation-delay:150ms] motion-reduce:animate-none"></span>
                <span class="size-1.5 rounded-full bg-brand animate-bounce [animation-delay:300ms] motion-reduce:animate-none"></span>
            </span>
            <span>{{ __('Generating brief…') }}</span>
        </div>
    @elseif ($brief->status->isFailed())
        <flux:callout variant="danger" icon="exclamation-circle" inline>
            <flux:callout.text>
                {{ $brief->error ?: __('Something went wrong. Try again.') }}
            </flux:callout.text>
        </flux:callout>
        <flux:error name="runBrief" />
    @elseif ($brief->status->isConfirmed())
        @if ($brief->confirmed_at !== null)
            <p class="text-xs text-ink-muted">
                {{ __('Confirmed :time', ['time' => $brief->confirmed_at->diffForHumans()]) }}
            </p>
        @endif

        <div class="rounded-xl border border-ghost bg-surface-card px-4 py-3 markdown-content text-sm min-w-0 max-w-full overflow-hidden">
            {{ \App\Support\AiReplyFormatter::toHtml($brief->content) }}
        </div>

        @if ($citedMessages->isNotEmpty())
            <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <span class="font-medium text-ink">{{ __('Cited messages:') }}</span>
                @foreach ($citedMessages as $citedMessage)
                    <a
                        href="#ai-message-{{ $citedMessage->id }}"
                        data-test="run-brief-source-{{ $citedMessage->id }}"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-ghost bg-surface-card text-accent-content hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                    >
                        {{ __('Message #:id', ['id' => $citedMessage->id]) }}
                    </a>
                @endforeach
            </div>
        @endif

        <flux:error name="runBrief" />

        <div class="flex flex-wrap items-center justify-end gap-2">
            <flux:modal.trigger :name="'run-with-agent-'.$brief->task_id">
                <flux:button
                    type="button"
                    size="sm"
                    variant="outline"
                    icon="play"
                    data-test="ask-start-run-button"
                    class="max-md:min-h-11"
                >
                    {{ __('Start run') }}
                </flux:button>
            </flux:modal.trigger>
        </div>
    @else
        <div class="rounded-xl border border-ghost bg-surface-card px-4 py-3 markdown-content text-sm min-w-0 max-w-full overflow-hidden">
            {{ \App\Support\AiReplyFormatter::toHtml($brief->content) }}
        </div>

        @if ($citedMessages->isNotEmpty())
            <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <span class="font-medium text-ink">{{ __('Cited messages:') }}</span>
                @foreach ($citedMessages as $citedMessage)
                    <a
                        href="#ai-message-{{ $citedMessage->id }}"
                        data-test="run-brief-source-{{ $citedMessage->id }}"
                        class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md border border-ghost bg-surface-card text-accent-content hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                    >
                        {{ __('Message #:id', ['id' => $citedMessage->id]) }}
                    </a>
                @endforeach
            </div>
        @endif

        <div class="space-y-2">
            <label for="run-brief-editor" class="block text-xs font-medium text-ink">
                {{ __('Edit brief') }}
            </label>
            <textarea
                id="run-brief-editor"
                wire:model="runBriefDraftContent"
                rows="4"
                data-test="run-brief-textarea"
                class="w-full resize-y rounded-xl border border-ghost bg-surface-card px-3.5 py-2.5 text-sm text-ink placeholder:text-ink-subtle outline-none focus:border-brand-strong focus:ring-4 focus:ring-brand/15 transition-shadow"
                placeholder="{{ __('Review or refine the brief before confirming…') }}"
            ></textarea>
        </div>

        <flux:error name="runBrief" />

        <div class="flex flex-wrap items-center justify-end gap-2">
            <flux:button
                type="button"
                size="sm"
                variant="ghost"
                wire:click="saveRunBriefDraft"
                data-test="save-run-brief-button"
                class="max-md:min-h-11"
            >
                {{ __('Save draft') }}
            </flux:button>

            <flux:button
                type="button"
                size="sm"
                variant="primary"
                icon="check"
                wire:click="confirmRunBrief"
                data-test="confirm-run-brief-button"
                class="max-md:min-h-11"
            >
                {{ __('Confirm brief') }}
            </flux:button>
        </div>
    @endif
</section>
