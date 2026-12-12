@props([
    'effortState',
    'hasPendingReply',
])

@if ($effortState['available'])
    <div class="flex flex-wrap items-center gap-2 min-w-0">
        <flux:dropdown position="top" align="end">
            <flux:button
                type="button"
                size="sm"
                variant="outline"
                :disabled="$hasPendingReply"
                data-test="ask-claude-effort-selector"
                aria-label="{{ __('Select effort: :effort', ['effort' => $effortState['label']]) }}"
                class="max-md:min-h-11 max-w-[9rem] sm:max-w-[11rem] bg-surface-low/70! dark:bg-surface-high!"
            >
                <span class="flex items-center gap-1.5 min-w-0">
                    <flux:icon.bolt variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
                    <span class="truncate text-xs font-medium text-ink">{{ $effortState['label'] }}</span>
                    <flux:icon.chevron-up variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
                </span>
            </flux:button>

            <flux:menu class="w-56 max-w-[calc(100vw-2rem)] bg-surface-card! border-ghost! rounded-2xl! shadow-ambient! p-1.5!">
                <flux:menu.group heading="{{ __('Effort') }}">
                    @foreach ($effortState['efforts'] as $effort)
                        @php
                            $isSelectedEffort = $effortState['effectiveEffortId'] === $effort['id'];
                        @endphp
                        <flux:menu.item
                            wire:key="ask-effort-{{ md5($effort['id']) }}"
                            wire:click="selectAgentEffort({{ \Illuminate\Support\Js::from($effort['id']) }})"
                            @class([
                                'items-center! py-2! px-2.5! rounded-xl!',
                                'bg-brand-tint/70! dark:bg-surface-high!' => $isSelectedEffort,
                            ])
                        >
                            <div class="flex items-center justify-between gap-2 w-full min-w-0">
                                <span class="text-sm font-medium text-ink truncate">{{ $effort['name'] }}</span>

                                @if ($isSelectedEffort)
                                    <flux:icon.check variant="mini" class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                                @endif
                            </div>
                        </flux:menu.item>
                    @endforeach
                </flux:menu.group>
            </flux:menu>
        </flux:dropdown>
    </div>
@endif
