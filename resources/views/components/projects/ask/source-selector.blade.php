@props([
    'sourceSummary',
    'selectedSource',
    'readySources',
    'signedOutSources' => collect(),
    'unavailableDevices',
    'availableConnections',
    'project',
    'hasPendingReply',
])

<flux:dropdown position="top" align="end">
    <flux:button
        type="button"
        size="sm"
        variant="outline"
        :disabled="$hasPendingReply"
        data-test="ask-source-selector"
        aria-label="{{ __('Select AI source: :source', ['source' => $sourceSummary['label']]) }}"
        class="max-md:min-h-11 max-w-[12.5rem] sm:max-w-[16rem] bg-surface-low/70! dark:bg-surface-high!"
    >
        <span class="flex items-center gap-1.5 min-w-0">
            @if ($sourceSummary['kind'] === 'device')
                <flux:icon.computer-desktop variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
                <span @class([
                    'size-1.5 rounded-full shrink-0',
                    'bg-emerald-500' => $sourceSummary['isOnline'],
                    'bg-ink-subtle' => ! $sourceSummary['isOnline'],
                ]) aria-hidden="true"></span>
            @else
                <flux:icon.cloud variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
            @endif
            <span class="truncate text-xs font-medium text-ink">{{ $sourceSummary['label'] }}</span>
            <flux:icon.chevron-up variant="micro" class="size-3.5 text-ink-muted shrink-0" aria-hidden="true" />
        </span>
    </flux:button>

    <flux:menu class="w-80 max-w-[calc(100vw-2rem)] bg-surface-card! border-ghost! rounded-2xl! shadow-ambient! p-1.5!">
        <flux:menu.group heading="{{ __('Your computer') }}">
            @forelse ($readySources as $entry)
                @php
                    $sourceKey = $entry['key'];
                    $device = $entry['device'];
                    $agent = $entry['agent'];
                    $isSelected = $selectedSource === $sourceKey;
                @endphp
                <flux:menu.item
                    wire:key="source-ready-{{ str_replace(':', '-', $sourceKey) }}"
                    wire:click="selectSource('{{ $sourceKey }}')"
                    @class([
                        'items-start! py-2! px-2.5! rounded-xl!',
                        'bg-brand-tint/70! dark:bg-surface-high!' => $isSelected,
                    ])
                >
                    <div class="flex items-start gap-2.5 w-full min-w-0">
                        <flux:icon.computer-desktop variant="mini" class="size-4 text-accent-content shrink-0 mt-0.5" aria-hidden="true" />
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="text-sm font-medium text-ink truncate">
                                    {{ __(':agent · :device', ['agent' => $agent->label(), 'device' => $device->name]) }}
                                </span>
                                <span class="size-1.5 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                            </div>
                            <p class="text-[11px] text-ink-muted mt-0.5 truncate">
                                {{ __('Reads your linked repo · read-only') }}
                            </p>
                        </div>
                        @if ($isSelected)
                            <flux:icon.check variant="mini" class="size-4 text-accent-content shrink-0 self-center" aria-hidden="true" />
                        @endif
                    </div>
                </flux:menu.item>
            @empty
                @if ($signedOutSources->isEmpty() && $unavailableDevices->isEmpty())
                    <div class="px-2.5 py-2 text-xs text-ink-muted">
                        {{ __('No computers paired yet.') }}
                    </div>
                @endif
            @endforelse

            @foreach ($signedOutSources as $entry)
                @php
                    $sourceKey = $entry['key'];
                    $device = $entry['device'];
                    $agent = $entry['agent'];
                @endphp
                <flux:menu.item
                    wire:key="source-signed-out-{{ str_replace(':', '-', $sourceKey) }}"
                    disabled
                    class="items-start! py-2! px-2.5! rounded-xl! opacity-75! cursor-not-allowed!"
                >
                    <div class="flex items-start gap-2.5 w-full min-w-0">
                        <flux:icon.computer-desktop variant="mini" class="size-4 text-amber-600 dark:text-amber-400 shrink-0 mt-0.5" aria-hidden="true" />
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="text-sm font-medium text-ink-muted truncate">
                                    {{ __(':agent · :device', ['agent' => $agent->label(), 'device' => $device->name]) }}
                                </span>
                                <span class="px-1.5 py-0.5 rounded-full text-[10px] font-medium bg-amber-50 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 shrink-0">
                                    {{ __(\App\Enums\AgentAuthStatus::SignedOut->label()) }}
                                </span>
                            </div>
                            <p class="text-[11px] text-amber-700 dark:text-amber-300 mt-0.5">
                                {{ __(\App\Enums\AgentAuthStatus::SignedOut->blockedReason($agent->label())) }}
                            </p>
                        </div>
                    </div>
                </flux:menu.item>
            @endforeach

            @foreach ($unavailableDevices as $device)
                <flux:menu.item
                    wire:key="source-unavailable-device-{{ $device->id }}"
                    disabled
                    class="items-start! py-2! px-2.5! rounded-xl! opacity-60! cursor-not-allowed!"
                >
                    <div class="flex items-start gap-2.5 w-full min-w-0">
                        <flux:icon.computer-desktop variant="mini" class="size-4 text-ink-subtle shrink-0 mt-0.5" aria-hidden="true" />
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <span class="text-sm font-medium text-ink-muted truncate">{{ $device->name }}</span>
                                <span class="px-1.5 py-0.5 rounded-full text-[10px] font-medium bg-surface-high text-ink-muted shrink-0">
                                    {{ __('Offline') }}
                                </span>
                            </div>
                            <p class="text-[11px] text-ink-subtle mt-0.5 truncate">
                                @if (! $device->isOnline())
                                    {{ $device->last_seen_at ? __('Last seen :time', ['time' => $device->last_seen_at->diffForHumans()]) : __('Unreachable') }}
                                @elseif (! $device->hasLinkedProject($project))
                                    {{ __('Project not linked') }}
                                @else
                                    {{ __('No Ask-capable agent detected') }}
                                @endif
                            </p>
                        </div>
                    </div>
                </flux:menu.item>
            @endforeach
        </flux:menu.group>

        @if ($availableConnections->isNotEmpty())
            <flux:menu.group heading="{{ __('API connections') }}">
                @foreach ($availableConnections as $connection)
                    @php
                        $isSelected = $selectedSource === 'connection:'.$connection->id;
                        $connectionLabel = filled($connection->model)
                            ? $connection->displayName().' · '.$connection->model
                            : $connection->displayName();
                    @endphp
                    <flux:menu.item
                        wire:key="source-connection-{{ $connection->id }}"
                        wire:click="selectSource('connection:{{ $connection->id }}')"
                        @class([
                            'items-start! py-2! px-2.5! rounded-xl!',
                            'bg-brand-tint/70! dark:bg-surface-high!' => $isSelected,
                        ])
                    >
                        <div class="flex items-start gap-2.5 w-full min-w-0">
                            <flux:icon.cloud variant="mini" class="size-4 text-ink-muted shrink-0 mt-0.5" aria-hidden="true" />
                            <div class="flex-1 min-w-0">
                                <div class="text-sm font-medium text-ink truncate">
                                    {{ $connectionLabel }}
                                </div>
                                <p class="text-[11px] text-ink-muted mt-0.5 truncate">
                                    {{ $connection->is_default ? __('Default · Cloud inference') : __('Cloud inference') }}
                                </p>
                            </div>
                            @if ($isSelected)
                                <flux:icon.check variant="mini" class="size-4 text-accent-content shrink-0 self-center" aria-hidden="true" />
                            @endif
                        </div>
                    </flux:menu.item>
                @endforeach
            </flux:menu.group>
        @endif
    </flux:menu>
</flux:dropdown>
