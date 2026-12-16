<?php

use App\Actions\Companion\CreateCompanionPingJobAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Enums\AgentAuthStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public const string COMPANION_REPOSITORY = 'Jeyker-Dev/keystone-companion';

    public const string INSTALL_COMMAND = 'curl -fsSL https://github.com/'.self::COMPANION_REPOSITORY.'/releases/latest/download/keystone-companion -o ~/.local/bin/keystone-companion && chmod +x ~/.local/bin/keystone-companion';

    public const string PAIR_COMMAND = 'keystone-companion pair';

    #[Locked]
    public ?int $revokingDeviceId = null;

    /**
     * Map of companion device ID to its latest tracked Ping job ID.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $pingJobIds = [];

    public bool $guideOpen = false;

    public function mount(): void
    {
        $this->guideOpen = $this->devices->isEmpty();
    }

    /**
     * @return Collection<int, CompanionDevice>
     */
    #[Computed]
    public function devices(): Collection
    {
        return CompanionDevice::query()
            ->where('user_id', Auth::id())
            ->whereNull('revoked_at')
            ->latest('last_seen_at')
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, CompanionJob>
     */
    #[Computed]
    public function pingJobs(): Collection
    {
        if ($this->pingJobIds === []) {
            return new Collection;
        }

        $jobs = CompanionJob::query()
            ->where('user_id', Auth::id())
            ->whereIn('id', array_values($this->pingJobIds))
            ->get()
            ->keyBy('companion_device_id');

        foreach ($jobs as $job) {
            if ($job->isPending() && $job->isExpired()) {
                $job->markExpired();
            }
        }

        return $jobs;
    }

    #[Computed]
    public function hasActivePingJobs(): bool
    {
        return $this->pingJobs->contains(
            static fn (CompanionJob $job): bool => ($job->isPending() && ! $job->isExpired()) || $job->isClaimed()
        );
    }

    #[Computed]
    public function revokingDevice(): ?CompanionDevice
    {
        if ($this->revokingDeviceId === null) {
            return null;
        }

        return $this->devices->firstWhere('id', $this->revokingDeviceId);
    }

    public function testConnection(int $deviceId, CreateCompanionPingJobAction $createPingJob): void
    {
        $device = CompanionDevice::query()->findOrFail($deviceId);
        $this->authorize('createJob', $device);

        if (! $device->isOnline()) {
            return;
        }

        try {
            $job = $createPingJob(Auth::user(), $device);
        } catch (BusinessRuleException $exception) {
            Flux::toast($exception->getMessage(), variant: 'danger');

            return;
        }

        $this->pingJobIds[$device->id] = $job->id;
        unset($this->pingJobs, $this->hasActivePingJobs);
    }

    public function refreshPingJobs(): void
    {
        unset($this->devices, $this->pingJobs, $this->hasActivePingJobs);
    }

    public function confirmRevoke(int $deviceId): void
    {
        $device = CompanionDevice::query()->findOrFail($deviceId);
        $this->authorize('revoke', $device);

        $this->revokingDeviceId = $device->id;
        unset($this->revokingDevice);

        Flux::modal('confirm-revoke-companion-device')->show();
    }

    public function revokeDevice(RevokeCompanionDeviceAction $revokeDevice): void
    {
        if ($this->revokingDeviceId === null) {
            return;
        }

        $device = CompanionDevice::query()->findOrFail($this->revokingDeviceId);
        $revokeDevice(Auth::user(), $device);

        unset($this->pingJobIds[$device->id]);
        $this->revokingDeviceId = null;
        unset($this->devices, $this->pingJobs, $this->hasActivePingJobs, $this->revokingDevice);

        if ($this->devices->isEmpty()) {
            $this->guideOpen = true;
        }

        Flux::modal('confirm-revoke-companion-device')->close();
        Flux::toast(__('Computer revoked.'), variant: 'success');
    }

    public function toggleGuide(): void
    {
        $this->guideOpen = ! $this->guideOpen;
    }

    public function openGuide(): void
    {
        $this->guideOpen = true;
    }

    public function agentLabel(string $slug): string
    {
        return CompanionAgentCli::tryFrom($slug)?->label() ?? $slug;
    }

    public function roundTripMs(CompanionJob $job): int
    {
        if ($job->completed_at === null) {
            return 0;
        }

        return (int) max(0, round($job->created_at->diffInMilliseconds($job->completed_at)));
    }
};
?>

<section
    id="computers"
    aria-labelledby="companion-devices-heading"
    @if ($this->hasActivePingJobs)
        wire:poll.2s="refreshPingJobs"
    @endif
    class="bg-surface-card rounded-2xl border border-ghost shadow-ambient p-6 sm:p-8 flex flex-col gap-6 min-w-0"
>
    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
        <div class="flex items-start gap-3.5 min-w-0">
            <div class="size-10 rounded-xl bg-brand-tint text-accent-content flex items-center justify-center shrink-0">
                <flux:icon.computer-desktop class="size-5" aria-hidden="true" />
            </div>

            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 id="companion-devices-heading" class="font-headline font-bold text-xl text-ink tracking-tight">
                        {{ __('Your computers') }}
                    </h2>

                    @if ($this->devices->isNotEmpty())
                        <span class="px-2.5 py-0.5 rounded-full text-xs font-medium bg-surface-low text-ink-muted">
                            {{ trans_choice(':count paired|:count paired', $this->devices->count(), ['count' => $this->devices->count()]) }}
                        </span>
                    @endif
                </div>

                <p class="text-sm text-ink-muted mt-1">
                    {{ __('Pair your computer with the Keystone Companion so Keystone can see it online and run local jobs.') }}
                </p>
            </div>
        </div>

        <flux:button
            type="button"
            variant="filled"
            icon="plus-circle"
            x-on:click="$wire.openGuide().then(() => $nextTick(() => document.getElementById('pair-computer-guide')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })))"
            data-test="pair-computer-button"
            class="shrink-0 max-md:min-h-11 self-start"
        >
            {{ __('Pair a computer') }}
        </flux:button>
    </div>

    @if ($this->devices->isEmpty())
        <div class="rounded-xl border border-ghost bg-surface-low/40 dark:bg-surface-low/50 p-6 flex flex-col items-center text-center gap-2">
            <div class="size-11 rounded-xl bg-surface-card border border-ghost flex items-center justify-center text-ink-muted">
                <flux:icon.computer-desktop class="size-6" aria-hidden="true" />
            </div>
            <h3 class="font-headline font-semibold text-base text-ink mt-1">
                {{ __('No computers paired yet') }}
            </h3>
            <p class="text-sm text-ink-muted max-w-md">
                {{ __('Follow the steps below to install the companion app on your machine and link it to your account.') }}
            </p>
        </div>
    @else
        <div class="flex flex-col gap-3.5">
            @foreach ($this->devices as $device)
                @php
                    $isOnline = $device->isOnline();
                    $pingJob = $this->pingJobs->get($device->id);
                    $isPingInFlight = $pingJob !== null && (($pingJob->isPending() && ! $pingJob->isExpired()) || $pingJob->isClaimed());
                    $agents = is_array($device->agents) ? $device->agents : [];
                @endphp

                <div
                    wire:key="companion-device-{{ $device->id }}"
                    class="rounded-xl border border-ghost bg-surface-low/40 dark:bg-surface-low/50 p-4 sm:p-5 flex flex-col gap-4 min-w-0"
                >
                    <div class="flex flex-col md:flex-row md:items-start justify-between gap-4">
                        <div class="flex items-start gap-3.5 min-w-0">
                            <div @class([
                                'size-10 rounded-xl flex items-center justify-center shrink-0 border border-ghost',
                                'bg-surface-card text-ink' => $isOnline,
                                'bg-surface-low text-ink-muted' => ! $isOnline,
                            ])>
                                <flux:icon.computer-desktop class="size-5" aria-hidden="true" />
                            </div>

                            <div class="flex flex-col gap-1 min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="font-headline font-semibold text-sm text-ink break-words">
                                        {{ $device->name }}
                                    </h3>

                                    @if ($isOnline)
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300">
                                            <span class="size-1.5 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                                            {{ __('Online') }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-medium bg-surface-high text-ink-muted">
                                            <span class="size-1.5 rounded-full bg-ink-subtle shrink-0" aria-hidden="true"></span>
                                            {{ __('Offline') }}
                                        </span>
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-muted">
                                    <span>{{ $device->platformLabel() }}</span>
                                    <span aria-hidden="true">·</span>
                                    <span class="font-mono">{{ __('Companion v:version', ['version' => $device->companion_version]) }}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>
                                        @if ($device->last_seen_at)
                                            {{ __('Last seen :time', ['time' => $device->last_seen_at->diffForHumans()]) }}
                                        @else
                                            {{ __('Last seen never') }}
                                        @endif
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center flex-wrap gap-2 shrink-0">
                            @if ($isOnline)
                                <flux:button
                                    type="button"
                                    size="sm"
                                    variant="filled"
                                    icon="signal"
                                    wire:click="testConnection({{ $device->id }})"
                                    :disabled="$isPingInFlight"
                                    data-test="test-connection-{{ $device->id }}"
                                    class="max-md:min-h-11"
                                >
                                    {{ __('Test connection') }}
                                </flux:button>
                            @else
                                <flux:tooltip :content="__('Computer is offline')">
                                    <span class="inline-flex" tabindex="0">
                                        <flux:button
                                            type="button"
                                            size="sm"
                                            variant="filled"
                                            icon="signal"
                                            disabled
                                            aria-disabled="true"
                                            data-test="test-connection-disabled-{{ $device->id }}"
                                            class="max-md:min-h-11 pointer-events-none"
                                        >
                                            {{ __('Test connection') }}
                                        </flux:button>
                                    </span>
                                </flux:tooltip>
                            @endif

                            <flux:button
                                type="button"
                                size="sm"
                                variant="ghost"
                                wire:click="confirmRevoke({{ $device->id }})"
                                data-test="revoke-companion-device-{{ $device->id }}"
                                class="text-danger! dark:text-red-400! max-md:min-h-11"
                            >
                                {{ __('Revoke') }}
                            </flux:button>
                        </div>
                    </div>

                    <div class="flex flex-col sm:flex-row sm:items-center gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-wider text-ink-muted shrink-0">
                            {{ __('Detected agents:') }}
                        </span>

                        @if ($agents === [])
                            <span class="text-xs text-ink-subtle">{{ __('None detected yet') }}</span>
                        @else
                            @php
                                $signedOutAgentReasons = [];
                            @endphp
                            <div class="flex flex-col gap-1.5">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @foreach ($agents as $agent)
                                        @php
                                            $agentSlug = (string) ($agent['name'] ?? '');
                                            $agentName = $this->agentLabel($agentSlug);
                                            $agentVersion = trim((string) ($agent['version'] ?? ''));
                                            $agentChipLabel = $agentVersion !== '' ? "{$agentName} {$agentVersion}" : $agentName;
                                            $agentCli = CompanionAgentCli::tryFrom($agentSlug);
                                            $authStatus = $agentCli instanceof CompanionAgentCli ? $device->agentAuthStatus($agentCli) : null;
                                            if ($authStatus === AgentAuthStatus::SignedOut) {
                                                $signedOutAgentReasons[] = __($authStatus->blockedReason($agentName));
                                            }
                                        @endphp
                                        <span @class([
                                            'inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-medium',
                                            'bg-amber-50 dark:bg-amber-950/60 border border-amber-300/80 dark:border-amber-700/70 text-amber-800 dark:text-amber-300' => $authStatus === AgentAuthStatus::SignedOut,
                                            'bg-surface-card border border-ghost text-ink' => $isOnline && $authStatus !== AgentAuthStatus::SignedOut,
                                            'bg-surface-high/70 text-ink-muted opacity-75' => ! $isOnline && $authStatus !== AgentAuthStatus::SignedOut,
                                        ])>
                                            @if ($authStatus === AgentAuthStatus::SignedOut)
                                                <span class="size-1.5 rounded-full bg-amber-500 shrink-0" aria-hidden="true"></span>
                                            @elseif ($authStatus === AgentAuthStatus::SignedIn && $isOnline)
                                                <span class="size-1.5 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                                            @elseif ($isOnline)
                                                <span class="size-1.5 rounded-full bg-brand shrink-0" aria-hidden="true"></span>
                                            @endif
                                            <span>{{ $agentChipLabel }}</span>
                                            @if ($authStatus !== null)
                                                <span class="text-[11px] font-semibold opacity-90">· {{ __($authStatus->label()) }}</span>
                                            @endif
                                        </span>
                                    @endforeach
                                </div>

                                @foreach ($signedOutAgentReasons as $reason)
                                    <p class="text-xs text-amber-700 dark:text-amber-300">
                                        {{ $reason }}
                                    </p>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @if ($pingJob !== null)
                        @if ($isPingInFlight)
                            <div
                                role="status"
                                aria-live="polite"
                                class="rounded-lg bg-brand-tint/70 dark:bg-blue-950/40 border border-ghost px-3.5 py-2.5 flex items-center gap-2.5 text-xs text-ink"
                            >
                                <svg class="size-4 text-accent-content animate-spin motion-reduce:animate-none shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle>
                                    <path class="opacity-80" fill="currentColor" d="M4 12a8 8 0 018-8v3a5 5 0 00-5 5H4z"></path>
                                </svg>
                                <span class="font-medium">{{ __('Waiting for the computer…') }}</span>
                            </div>
                        @elseif ($pingJob->status === CompanionJobStatus::Completed)
                            <div
                                role="status"
                                aria-live="polite"
                                class="rounded-lg bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200/70 dark:border-emerald-800/60 px-3.5 py-2.5 flex items-center gap-2 text-xs text-emerald-800 dark:text-emerald-200"
                            >
                                <flux:icon.check-circle class="size-4 text-emerald-600 dark:text-emerald-400 shrink-0" aria-hidden="true" />
                                <span class="font-medium">
                                    {{ __('Ping round trip :ms ms', ['ms' => $this->roundTripMs($pingJob)]) }}
                                </span>
                            </div>
                        @elseif ($pingJob->status === CompanionJobStatus::Failed)
                            <div
                                role="status"
                                aria-live="polite"
                                class="rounded-lg bg-red-50 dark:bg-red-950/50 border border-red-200/70 dark:border-red-900/60 px-3.5 py-2.5 flex items-center gap-2 text-xs text-red-800 dark:text-red-200"
                            >
                                <flux:icon.x-circle class="size-4 text-danger dark:text-red-400 shrink-0" aria-hidden="true" />
                                <span class="font-medium break-words">
                                    {{ $pingJob->result['reason'] ?? __('Connection test failed.') }}
                                </span>
                            </div>
                        @elseif ($pingJob->status === CompanionJobStatus::Expired)
                            <div
                                role="status"
                                aria-live="polite"
                                class="rounded-lg bg-surface-high/80 border border-ghost px-3.5 py-2.5 flex items-center gap-2 text-xs text-ink-muted"
                            >
                                <flux:icon.clock class="size-4 shrink-0" aria-hidden="true" />
                                <span class="font-medium">{{ __('The computer did not answer in time') }}</span>
                            </div>
                        @endif
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    <div
        id="pair-computer-guide"
        class="rounded-xl border border-ghost bg-surface-low/40 dark:bg-surface-low/50 overflow-hidden"
    >
        <button
            type="button"
            wire:click="toggleGuide"
            aria-expanded="{{ $guideOpen ? 'true' : 'false' }}"
            aria-controls="pair-computer-guide-body"
            data-test="toggle-pair-guide"
            class="w-full px-4 sm:px-5 py-3.5 min-h-11 flex items-center justify-between gap-3 text-left hover:bg-surface-low transition-colors cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
        >
            <div class="flex items-center gap-3 min-w-0">
                <div class="size-8 rounded-lg bg-surface-card border border-ghost flex items-center justify-center text-ink-muted shrink-0">
                    <flux:icon.command-line class="size-4" aria-hidden="true" />
                </div>
                <span class="font-headline font-semibold text-sm text-ink">
                    {{ __('How to pair a computer') }}
                </span>
            </div>

            <flux:icon.chevron-down
                @class([
                    'size-4 text-ink-muted transition-transform duration-200 shrink-0',
                    'rotate-180' => $guideOpen,
                ])
                aria-hidden="true"
            />
        </button>

        @if ($guideOpen)
            <div
                id="pair-computer-guide-body"
                class="px-4 sm:px-5 pb-5 pt-2 grid grid-cols-1 md:grid-cols-3 gap-4 border-t border-ghost"
            >
                <div
                    class="flex flex-col gap-2 min-w-0"
                    x-data="{
                        state: 'idle',
                        statusMessage: '',
                        lastMessage: '',
                        timer: null,
                        async copy(text) {
                            clearTimeout(this.timer);
                            this.state = 'idle';
                            this.statusMessage = '';
                            try {
                                await navigator.clipboard.writeText(text);
                                this.state = 'copied';
                                let message = 'Copied';
                                if (message === this.lastMessage) {
                                    message += '\u00A0';
                                }
                                this.lastMessage = message;
                                this.statusMessage = message;
                            } catch {
                                this.state = 'failed';
                                let message = 'Copy failed';
                                if (message === this.lastMessage) {
                                    message += '\u00A0';
                                }
                                this.lastMessage = message;
                                this.statusMessage = message;
                            }
                            this.timer = setTimeout(() => {
                                this.state = 'idle';
                                this.statusMessage = '';
                            }, 2000);
                        }
                    }"
                >
                    <div class="flex items-center gap-2">
                        <span class="size-5 rounded-full bg-brand text-brand-ink text-xs font-bold inline-flex items-center justify-center shrink-0">1</span>
                        <span class="font-headline font-semibold text-sm text-ink">{{ __('Install the companion') }}</span>
                    </div>
                    <p class="text-xs text-ink-muted">{{ __('Run in your terminal (macOS, Linux, or WSL2):') }}</p>
                    <div class="mt-auto flex items-center justify-between gap-2 bg-zinc-900 dark:bg-zinc-950 text-zinc-100 rounded-lg px-3 py-2 border border-ghost min-w-0">
                        <code id="companion-install-cmd" class="font-mono text-xs text-zinc-200 truncate">{{ self::INSTALL_COMMAND }}</code>
                        <button
                            type="button"
                            aria-label="{{ __('Copy install command') }}"
                            @click="copy(@js(self::INSTALL_COMMAND))"
                            class="min-w-8 min-h-8 max-md:min-w-11 max-md:min-h-11 inline-flex items-center justify-center rounded-md text-zinc-300 hover:text-white hover:bg-zinc-800 transition-colors shrink-0 cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                        >
                            <flux:icon.document-duplicate x-show="state !== 'copied'" class="size-4" aria-hidden="true" />
                            <flux:icon.check x-show="state === 'copied'" x-cloak class="size-4 text-emerald-400" aria-hidden="true" />
                        </button>
                    </div>
                    <span
                        role="status"
                        x-text="statusMessage"
                        :class="statusMessage ? 'opacity-100' : 'opacity-0'"
                        class="text-[11px] font-medium text-ink-muted transition-opacity duration-150 min-h-4"
                    ></span>
                </div>

                <div
                    class="flex flex-col gap-2 min-w-0"
                    x-data="{
                        state: 'idle',
                        statusMessage: '',
                        lastMessage: '',
                        timer: null,
                        async copy(text) {
                            clearTimeout(this.timer);
                            this.state = 'idle';
                            this.statusMessage = '';
                            try {
                                await navigator.clipboard.writeText(text);
                                this.state = 'copied';
                                let message = 'Copied';
                                if (message === this.lastMessage) {
                                    message += '\u00A0';
                                }
                                this.lastMessage = message;
                                this.statusMessage = message;
                            } catch {
                                this.state = 'failed';
                                let message = 'Copy failed';
                                if (message === this.lastMessage) {
                                    message += '\u00A0';
                                }
                                this.lastMessage = message;
                                this.statusMessage = message;
                            }
                            this.timer = setTimeout(() => {
                                this.state = 'idle';
                                this.statusMessage = '';
                            }, 2000);
                        }
                    }"
                >
                    <div class="flex items-center gap-2">
                        <span class="size-5 rounded-full bg-brand text-brand-ink text-xs font-bold inline-flex items-center justify-center shrink-0">2</span>
                        <span class="font-headline font-semibold text-sm text-ink">{{ __('Start pairing') }}</span>
                    </div>
                    <p class="text-xs text-ink-muted">{{ __('Run the pair command on your computer:') }}</p>
                    <div class="mt-auto flex items-center justify-between gap-2 bg-zinc-900 dark:bg-zinc-950 text-zinc-100 rounded-lg px-3 py-2 border border-ghost min-w-0">
                        <code id="companion-pair-cmd" class="font-mono text-xs text-zinc-200 truncate">{{ self::PAIR_COMMAND }}</code>
                        <button
                            type="button"
                            aria-label="{{ __('Copy pair command') }}"
                            @click="copy(@js(self::PAIR_COMMAND))"
                            class="min-w-8 min-h-8 max-md:min-w-11 max-md:min-h-11 inline-flex items-center justify-center rounded-md text-zinc-300 hover:text-white hover:bg-zinc-800 transition-colors shrink-0 cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                        >
                            <flux:icon.document-duplicate x-show="state !== 'copied'" class="size-4" aria-hidden="true" />
                            <flux:icon.check x-show="state === 'copied'" x-cloak class="size-4 text-emerald-400" aria-hidden="true" />
                        </button>
                    </div>
                    <span
                        role="status"
                        x-text="statusMessage"
                        :class="statusMessage ? 'opacity-100' : 'opacity-0'"
                        class="text-[11px] font-medium text-ink-muted transition-opacity duration-150 min-h-4"
                    ></span>
                </div>

                <div class="flex flex-col gap-2 min-w-0">
                    <div class="flex items-center gap-2">
                        <span class="size-5 rounded-full bg-brand text-brand-ink text-xs font-bold inline-flex items-center justify-center shrink-0">3</span>
                        <span class="font-headline font-semibold text-sm text-ink">{{ __('Approve in browser') }}</span>
                    </div>
                    <p class="text-xs text-ink-muted">
                        {{ __('Open the link it shows and enter the 8-character code.') }}
                    </p>
                    <div class="mt-auto pt-1">
                        <a
                            href="{{ route('companion.pair') }}"
                            wire:navigate
                            class="inline-flex items-center gap-1.5 text-xs font-semibold text-accent-content hover:underline min-h-8 max-md:min-h-11 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded-md"
                        >
                            <span>{{ __('Open pairing page') }}</span>
                            <flux:icon.arrow-right class="size-3.5" aria-hidden="true" />
                        </a>
                    </div>
                    <span class="min-h-4" aria-hidden="true"></span>
                </div>
            </div>
        @endif
    </div>

    <flux:modal name="confirm-revoke-companion-device" class="w-[calc(100vw-2rem)] max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Revoke computer?') }}</flux:heading>
                <flux:text class="mt-2">
                    @if ($this->revokingDevice)
                        {{ __('This will immediately revoke access for :name. Its device token will stop working and you will need to pair it again to reconnect.', ['name' => $this->revokingDevice->name]) }}
                    @else
                        {{ __('This computer will immediately lose access to Keystone and its device token will stop working.') }}
                    @endif
                </flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button type="button" variant="ghost" class="max-md:min-h-11">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button
                    type="button"
                    variant="danger"
                    wire:click="revokeDevice"
                    data-test="confirm-revoke-companion-device-button"
                    class="max-md:min-h-11"
                >
                    {{ __('Revoke') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>
</section>
