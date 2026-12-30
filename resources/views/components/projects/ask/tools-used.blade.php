@props([
    'message',
])

@php
    $grouped = $message->groupedToolsUsed();
    $filesRead = $grouped['files'];
    $skills = $grouped['skills'];
    $mcpCalls = $grouped['mcp_calls'];
    $commands = $grouped['commands'];
    $hasRich = $message->hasRichToolsUsed();

    $summaryParts = [];
    if ($filesRead !== []) {
        $summaryParts[] = trans_choice(':count file|:count files', count($filesRead), ['count' => count($filesRead)]);
    }
    if ($skills !== []) {
        $summaryParts[] = trans_choice(':count skill|:count skills', count($skills), ['count' => count($skills)]);
    }
    if ($mcpCalls !== []) {
        $summaryParts[] = trans_choice(':count MCP|:count MCP', count($mcpCalls), ['count' => count($mcpCalls)]);
    }
    if ($commands !== []) {
        $summaryParts[] = trans_choice(':count command|:count commands', count($commands), ['count' => count($commands)]);
    }

    $outcomeClasses = static fn (string $outcome): string => match ($outcome) {
        'allowed' => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
        'denied' => 'border-red-200 bg-danger-tint text-danger dark:border-red-900 dark:bg-red-950/60 dark:text-red-300',
        default => 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    };
@endphp

@if (! $hasRich && $filesRead !== [])
    <details class="group rounded-xl border border-ghost bg-surface-low/60 dark:bg-surface-low px-3.5 py-2 text-xs text-ink-muted">
        <summary class="flex items-center justify-between gap-2 cursor-pointer list-none select-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded">
            <span class="flex items-center gap-2 min-w-0">
                <flux:icon.folder-open variant="micro" class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                <span class="font-medium text-ink shrink-0">
                    {{ trans_choice('Read :count file|Read :count files', count($filesRead), ['count' => count($filesRead)]) }}:
                </span>
                <span class="font-mono text-ink-muted truncate">
                    {{ implode(', ', array_slice($filesRead, 0, 3)) }}@if (count($filesRead) > 3), …@endif
                </span>
            </span>
            <flux:icon.chevron-down variant="micro" class="size-4 text-ink-subtle shrink-0 transition-transform duration-150 group-open:rotate-180" aria-hidden="true" />
        </summary>
        <ul class="mt-2 pt-2 border-t border-ghost space-y-1 font-mono text-[11px] text-ink-muted wrap-anywhere">
            @foreach ($filesRead as $filePath)
                <li class="flex items-center gap-1.5">
                    <span class="text-ink-subtle select-none" aria-hidden="true">·</span>
                    <code>{{ $filePath }}</code>
                </li>
            @endforeach
        </ul>
    </details>
@elseif ($hasRich)
    <details
        data-test="ask-tools-used"
        class="group rounded-xl border border-ghost bg-surface-low/60 dark:bg-surface-low px-3.5 py-2 text-xs text-ink-muted"
    >
        <summary class="flex items-center justify-between gap-2 cursor-pointer list-none select-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded">
            <span class="flex items-center gap-2 min-w-0">
                <flux:icon.wrench-screwdriver variant="micro" class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                <span class="font-medium text-ink shrink-0">{{ __('Tools used') }}</span>
                @if ($summaryParts !== [])
                    <span class="text-ink-muted truncate">· {{ implode(' · ', $summaryParts) }}</span>
                @endif
            </span>
            <flux:icon.chevron-down variant="micro" class="size-4 text-ink-subtle shrink-0 transition-transform duration-150 group-open:rotate-180" aria-hidden="true" />
        </summary>

        <div class="mt-2.5 pt-2.5 border-t border-ghost space-y-3 text-xs">
            @if ($filesRead !== [])
                <div class="space-y-1">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-ink-subtle">
                        {{ trans_choice('Read :count file|Read :count files', count($filesRead), ['count' => count($filesRead)]) }}
                    </p>
                    <ul class="space-y-1 font-mono text-[11px] text-ink-muted wrap-anywhere">
                        @foreach ($filesRead as $filePath)
                            <li class="flex items-center gap-1.5">
                                <span class="text-ink-subtle select-none" aria-hidden="true">·</span>
                                <code>{{ $filePath }}</code>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($skills !== [])
                <div class="space-y-1.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-ink-subtle">
                        {{ __('Skills') }}
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($skills as $skillName)
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-brand-tint text-brand-deep dark:text-accent-content border border-brand/20 text-[11px] font-medium">
                                <flux:icon.sparkles variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                {{ $skillName }}
                            </span>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($mcpCalls !== [])
                <div class="space-y-1.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-ink-subtle">
                        {{ __('MCP tools') }}
                    </p>
                    <ul class="space-y-1.5">
                        @foreach ($mcpCalls as $mcpCall)
                            <li class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-mono text-[11px] text-ink break-all">
                                    {{ $mcpCall['server'] }} · {{ $mcpCall['tool'] }}
                                </span>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border text-[11px] font-semibold shrink-0 {{ $outcomeClasses($mcpCall['outcome']) }}">
                                    @if ($mcpCall['outcome'] === 'allowed')
                                        <flux:icon.check variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    @elseif ($mcpCall['outcome'] === 'denied')
                                        <flux:icon.x-mark variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    @else
                                        <flux:icon.exclamation-triangle variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    @endif
                                    {{ __(ucfirst($mcpCall['outcome'])) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($commands !== [])
                <div class="space-y-1.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-ink-subtle">
                        {{ __('Commands') }}
                    </p>
                    <ul class="space-y-1.5">
                        @foreach ($commands as $command)
                            <li class="flex flex-wrap items-center justify-between gap-2">
                                <code class="font-mono text-[11px] text-ink break-all">{{ $command['text'] }}</code>
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border text-[11px] font-semibold shrink-0 {{ $outcomeClasses($command['outcome']) }}">
                                    @if ($command['outcome'] === 'allowed')
                                        <flux:icon.check variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    @elseif ($command['outcome'] === 'denied')
                                        <flux:icon.x-mark variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    @else
                                        <flux:icon.exclamation-triangle variant="micro" class="size-3 shrink-0" aria-hidden="true" />
                                    @endif
                                    {{ __(ucfirst($command['outcome'])) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </details>
@elseif ($message->hasNoToolAccess())
    <div
        data-test="ask-no-tools-{{ $message->id }}"
        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-ghost bg-surface-low text-[11px] font-medium text-ink-muted"
    >
        <flux:icon.no-symbol variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
        {{ __('No tools') }}
    </div>
@endif
