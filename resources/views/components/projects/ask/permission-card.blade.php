@props([
    'permission',
    'deviceName',
    'isOwner',
])

@php
    $isMcp = $permission->isMcpRequest();
    $expiresTimestamp = $permission->expires_at->timestamp;
    $isInitiallyExpired = $permission->isExpired();
    $allowOptionId = $permission->allowOptionId();
    $rejectOptionId = $permission->rejectOptionId();
@endphp

<div
    data-test="ask-permission-{{ $permission->id }}"
    class="bg-surface-card rounded-2xl border border-amber-300/80 dark:border-amber-700/70 border-l-4 border-l-amber-500 shadow-ambient p-4 space-y-3 min-w-0"
    x-data="{
        copiedCommand: false,
        expiresAt: {{ $expiresTimestamp }},
        nowSeconds: Math.floor(Date.now() / 1000),
        expiredRefreshTriggered: false,
        timer: null,
        init() {
            this.handleExpiration();
            if (! this.isExpired()) {
                this.timer = setInterval(() => {
                    this.nowSeconds = Math.floor(Date.now() / 1000);
                    this.handleExpiration();
                }, 1000);
            }
        },
        destroy() {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },
        remainingSeconds() {
            return Math.max(0, this.expiresAt - this.nowSeconds);
        },
        isExpired() {
            return this.remainingSeconds() === 0;
        },
        handleExpiration() {
            if (! this.isExpired()) {
                return;
            }
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
            if (typeof this.isPermissionDecided === 'function' && this.isPermissionDecided({{ $permission->id }})) {
                return;
            }
            if (! this.expiredRefreshTriggered) {
                this.expiredRefreshTriggered = true;
                if (this.$wire && typeof this.$wire.$refresh === 'function') {
                    this.$wire.$refresh();
                }
            }
        },
        remainingText() {
            const remaining = this.remainingSeconds();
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
        <div class="flex items-center gap-2 min-w-0">
            <div class="size-7 rounded-lg bg-amber-100 dark:bg-amber-950/70 text-amber-700 dark:text-amber-300 flex items-center justify-center shrink-0">
                @if ($isMcp)
                    <flux:icon.wrench-screwdriver variant="micro" class="size-4" aria-hidden="true" />
                @else
                    <flux:icon.command-line variant="micro" class="size-4" aria-hidden="true" />
                @endif
            </div>
            <h3 class="font-headline font-semibold text-sm text-ink">
                {{ $isMcp ? __('Antigravity wants to use an MCP tool') : __('Antigravity wants to run a command') }}
            </h3>
        </div>

        @if (! $isInitiallyExpired)
            <span
                x-show="! isPermissionDecided({{ $permission->id }}) && ! isExpired()"
                data-test="ask-permission-status-pending-{{ $permission->id }}"
                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300 text-[11px] font-semibold"
            >
                <span class="size-1.5 rounded-full bg-amber-500" aria-hidden="true"></span>
                {{ __('Awaiting approval') }}
            </span>
        @endif
        <span
            x-show="! isPermissionDecided({{ $permission->id }}) && isExpired()"
            @if (! $isInitiallyExpired) x-cloak @endif
            data-test="ask-permission-status-expired-{{ $permission->id }}"
            class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border text-[11px] font-semibold {{ \App\Enums\AgentPermissionStatus::Expired->badgeClasses() }}"
        >
            {{ __(\App\Enums\AgentPermissionStatus::Expired->label()) }}
        </span>
        <span
            x-show="decidedPermissionStatus({{ $permission->id }}) === '{{ \App\Enums\AgentPermissionStatus::Allowed->value }}'"
            x-cloak
            data-test="ask-permission-status-allowed-{{ $permission->id }}"
            class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border text-[11px] font-semibold {{ \App\Enums\AgentPermissionStatus::Allowed->badgeClasses() }}"
        >
            {{ __(\App\Enums\AgentPermissionStatus::Allowed->label()) }}
        </span>
        <span
            x-show="decidedPermissionStatus({{ $permission->id }}) === '{{ \App\Enums\AgentPermissionStatus::Denied->value }}'"
            x-cloak
            data-test="ask-permission-status-denied-{{ $permission->id }}"
            class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full border text-[11px] font-semibold {{ \App\Enums\AgentPermissionStatus::Denied->badgeClasses() }}"
        >
            {{ __(\App\Enums\AgentPermissionStatus::Denied->label()) }}
        </span>
    </div>

    <div class="rounded-xl bg-zinc-900 dark:bg-zinc-950 text-zinc-100 px-3.5 py-2.5 min-w-0 space-y-1.5">
        <div class="flex items-start justify-between gap-2 min-w-0">
            <code class="font-mono text-xs break-all whitespace-pre-wrap min-w-0">{{ $permission->title }}</code>

            <button
                type="button"
                x-on:click="copyCommand()"
                aria-label="{{ __('Copy command') }}"
                class="shrink-0 inline-flex items-center gap-1 rounded-md px-2 py-1 min-h-7 max-md:min-h-11 max-md:min-w-11 justify-center text-xs font-medium text-zinc-300 hover:text-white hover:bg-zinc-800 transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
            >
                <flux:icon x-show="!copiedCommand" name="clipboard-document" variant="micro" class="size-3.5" aria-hidden="true" />
                <flux:icon x-show="copiedCommand" x-cloak name="check" variant="micro" class="size-3.5 text-emerald-400" aria-hidden="true" />
            </button>
        </div>

        <div class="flex items-center gap-1.5 text-[11px] text-zinc-400 min-w-0" data-test="ask-permission-folder-{{ $permission->id }}">
            <flux:icon.folder variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
            @if (filled($permission->folder))
                <span class="shrink-0">{{ __('Folder') }}:</span>
                <code class="font-mono break-all min-w-0">{{ $permission->folder }}</code>
            @else
                <span>{{ __('Unknown folder') }}</span>
            @endif
        </div>

        @if (filled($permission->blocked_path))
            <div class="flex items-center gap-1.5 text-[11px] text-amber-700 dark:text-amber-400 min-w-0" data-test="ask-permission-blocked-path-{{ $permission->id }}">
                <flux:icon.exclamation-triangle variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                <span class="min-w-0">{{ __('Touches a blocked path: :path', ['path' => $permission->blocked_path]) }}</span>
            </div>
        @endif
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-ink-muted">
        <span class="inline-flex items-center gap-1.5 min-w-0">
            <flux:icon.shield-check variant="micro" class="size-4 text-accent-content shrink-0" aria-hidden="true" />
            <span class="break-words">{{ __('Runs in your linked repository on :device', ['device' => $deviceName]) }}</span>
        </span>

        @if (! $isInitiallyExpired)
            <span
                x-show="! isPermissionDecided({{ $permission->id }}) && ! isExpired()"
                data-test="ask-permission-countdown-{{ $permission->id }}"
                class="inline-flex items-center gap-1.5 font-medium tabular-nums shrink-0"
            >
                <flux:icon.clock variant="micro" class="size-4 text-amber-600 dark:text-amber-400 shrink-0" aria-hidden="true" />
                <span>
                    {{ __('Auto-deny in') }}
                    <span class="text-amber-700 dark:text-amber-300 font-semibold" x-text="remainingText()">
                        {{ gmdate('i:s', (int) max(0, now()->diffInSeconds($permission->expires_at, false))) }}
                    </span>
                </span>
            </span>
        @endif
        <span
            x-show="! isPermissionDecided({{ $permission->id }}) && isExpired()"
            @if (! $isInitiallyExpired) x-cloak @endif
            data-test="ask-permission-expired-{{ $permission->id }}"
            class="inline-flex items-center gap-1.5 font-medium text-ink-subtle shrink-0"
        >
            <flux:icon.clock variant="micro" class="size-4 text-ink-subtle shrink-0" aria-hidden="true" />
            <span>{{ __('Expired') }}</span>
        </span>
    </div>

    @if ($isOwner && ($allowOptionId !== null || $rejectOptionId !== null))
        <div x-show="! isPermissionDecided({{ $permission->id }})" class="flex flex-wrap items-center justify-end gap-2 pt-0.5">
            @if ($rejectOptionId !== null)
                <flux:button
                    type="button"
                    size="sm"
                    variant="ghost"
                    x-on:click="submitPermissionDecision({{ $permission->id }}, false)"
                    x-bind:disabled="isPermissionLocked({{ $permission->id }}) || isExpired()"
                    :disabled="$isInitiallyExpired"
                    data-test="deny-ask-permission-{{ $permission->id }}"
                    class="max-md:min-h-11"
                >
                    {{ __('Deny') }}
                </flux:button>
            @endif

            @if ($allowOptionId !== null)
                <flux:button
                    type="button"
                    size="sm"
                    variant="primary"
                    x-on:click="submitPermissionDecision({{ $permission->id }}, true)"
                    x-bind:disabled="isPermissionLocked({{ $permission->id }}) || isExpired()"
                    :disabled="$isInitiallyExpired"
                    data-test="allow-ask-permission-{{ $permission->id }}"
                    class="max-md:min-h-11"
                >
                    {{ __('Allow') }}
                </flux:button>
            @endif
        </div>
    @endif
</div>
