@props([
    'modelState',
    'hasPendingReply',
])

@if ($modelState['available'])
    <div class="flex flex-wrap items-center gap-2 min-w-0">
        <flux:dropdown position="top" align="end">
            <flux:button
                type="button"
                size="sm"
                variant="outline"
                :disabled="$hasPendingReply"
                data-test="ask-model-selector"
                aria-label="{{ __('Select model: :model', ['model' => $modelState['label']]) }}"
                class="max-md:min-h-11 max-w-[11.5rem] sm:max-w-[14rem] bg-surface-low/70! dark:bg-surface-high!"
            >
                <span class="flex items-center gap-1.5 min-w-0">
                    <flux:icon.cpu-chip variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
                    <span class="truncate text-xs font-medium text-ink">{{ $modelState['label'] }}</span>
                    <flux:icon.chevron-up variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
                </span>
            </flux:button>

            <flux:menu class="w-72 max-w-[calc(100vw-2rem)] bg-surface-card! border-ghost! rounded-2xl! shadow-ambient! p-1.5!">
                <flux:menu.group heading="{{ __('Model') }}">
                    @foreach ($modelState['families'] as $family)
                        @php
                            $isSelectedFamily = ($modelState['activeFamily']['family'] ?? null) === $family['family'];
                        @endphp
                        <flux:menu.item
                            wire:key="ask-model-family-{{ md5($family['family']) }}"
                            wire:click="selectAgentModelFamily({{ \Illuminate\Support\Js::from($family['family']) }})"
                            @class([
                                'items-center! py-2! px-2.5! rounded-xl!',
                                'bg-brand-tint/70! dark:bg-surface-high!' => $isSelectedFamily,
                            ])
                        >
                            <div class="flex items-center justify-between gap-2 w-full min-w-0">
                                <span class="text-sm font-medium text-ink truncate">
                                    {{ $family['family'] }}
                                </span>

                                <div class="flex items-center gap-1.5 shrink-0">
                                    @if ($family['isDefault'])
                                        <span class="px-1.5 py-0.5 rounded-full text-[10px] font-medium bg-brand-tint text-brand-deep dark:text-accent-content">
                                            {{ __('Default') }}
                                        </span>
                                    @endif

                                    @if ($isSelectedFamily)
                                        <flux:icon.check variant="mini" class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                                    @endif
                                </div>
                            </div>
                        </flux:menu.item>
                    @endforeach
                </flux:menu.group>
            </flux:menu>
        </flux:dropdown>

        @if (($modelState['activeFamily']['hasMultipleEfforts'] ?? false) === true)
            <flux:radio.group
                variant="segmented"
                size="sm"
                data-test="ask-effort-selector"
                aria-label="{{ __('Reasoning effort') }}"
                class="max-md:h-11!"
            >
                @foreach ($modelState['activeFamily']['options'] as $option)
                    <flux:radio
                        wire:key="ask-effort-{{ $option['id'] }}"
                        value="{{ $option['id'] }}"
                        :checked="$option['id'] === $modelState['effectiveModelId']"
                        wire:click="selectAgentModel('{{ $option['id'] }}')"
                        :disabled="$hasPendingReply"
                        class="px-2.5! text-xs! max-md:min-h-9"
                    >
                        {{ $option['effortLabel'] }}
                    </flux:radio>
                @endforeach
            </flux:radio.group>
        @endif
    </div>
@endif
