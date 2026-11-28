<?php

use App\Actions\Companion\ApproveCompanionPairingAction;
use App\Actions\Companion\DenyCompanionPairingAction;
use App\Actions\Companion\LookupCompanionPairingAction;
use App\Exceptions\Companion\CompanionPairingLookupRateLimitedException;
use App\Exceptions\Companion\ExpiredCompanionPairingCodeException;
use App\Exceptions\Companion\InvalidCompanionPairingCodeException;
use App\Models\CompanionPairing;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Pair a computer')] class extends Component
{
    private const string GENERIC_INVALID_MESSAGE = 'This code is invalid or has expired.';

    private const string OUTCOME_APPROVED = 'approved';

    private const string OUTCOME_DENIED = 'denied';

    public string $code = '';

    #[Locked]
    public ?string $matchedUserCode = null;

    #[Locked]
    public ?string $outcome = null;

    #[Locked]
    public ?string $completedDeviceName = null;

    #[Locked]
    public ?string $completedDevicePlatform = null;

    #[Locked]
    public ?string $completedDeviceVersion = null;

    public function mount(LookupCompanionPairingAction $lookupPairing): void
    {
        $queryCode = request()->query('code');

        if (! is_string($queryCode) || trim($queryCode) === '') {
            return;
        }

        $this->code = $this->formatUserCode($queryCode);

        if (strlen(CompanionPairing::normalizeUserCode($this->code)) === CompanionPairing::CODE_LENGTH) {
            $this->lookup($lookupPairing);
        }
    }

    #[Computed]
    public function matchedPairing(): ?CompanionPairing
    {
        if ($this->matchedUserCode === null) {
            return null;
        }

        $pairing = CompanionPairing::query()
            ->where('user_code', $this->matchedUserCode)
            ->first();

        if ($pairing === null || ! $pairing->isPending() || $pairing->isExpired()) {
            return null;
        }

        return $pairing;
    }

    public function lookup(LookupCompanionPairingAction $lookupPairing): void
    {
        $this->resetErrorBag();
        $this->outcome = null;
        $this->matchedUserCode = null;
        $this->code = $this->formatUserCode($this->code);

        try {
            $pairing = $lookupPairing(Auth::user(), $this->code);
            $this->matchedUserCode = $pairing->user_code;
            unset($this->matchedPairing);
        } catch (CompanionPairingLookupRateLimitedException $exception) {
            $this->addError('code', $exception->getMessage());
        } catch (InvalidCompanionPairingCodeException|ExpiredCompanionPairingCodeException) {
            $this->addError('code', self::GENERIC_INVALID_MESSAGE);
        }
    }

    public function changeCode(): void
    {
        $this->matchedUserCode = null;
        $this->outcome = null;
        $this->code = '';
        $this->resetErrorBag();
        unset($this->matchedPairing);
    }

    public function approve(ApproveCompanionPairingAction $approvePairing): void
    {
        $this->resetErrorBag();

        if ($this->matchedUserCode === null) {
            $this->addError('code', self::GENERIC_INVALID_MESSAGE);

            return;
        }

        try {
            $pairing = $approvePairing(Auth::user(), $this->matchedUserCode);
        } catch (InvalidCompanionPairingCodeException|ExpiredCompanionPairingCodeException) {
            $this->matchedUserCode = null;
            unset($this->matchedPairing);
            $this->addError('code', self::GENERIC_INVALID_MESSAGE);

            return;
        }

        $this->completedDeviceName = $pairing->device_name;
        $this->completedDevicePlatform = $pairing->platformLabel();
        $this->completedDeviceVersion = $pairing->companion_version;
        $this->matchedUserCode = null;
        $this->outcome = self::OUTCOME_APPROVED;
        unset($this->matchedPairing);
    }

    public function deny(DenyCompanionPairingAction $denyPairing): void
    {
        $this->resetErrorBag();

        if ($this->matchedUserCode === null) {
            $this->addError('code', self::GENERIC_INVALID_MESSAGE);

            return;
        }

        try {
            $denyPairing(Auth::user(), $this->matchedUserCode);
        } catch (InvalidCompanionPairingCodeException|ExpiredCompanionPairingCodeException) {
            $this->matchedUserCode = null;
            unset($this->matchedPairing);
            $this->addError('code', self::GENERIC_INVALID_MESSAGE);

            return;
        }

        $this->matchedUserCode = null;
        $this->outcome = self::OUTCOME_DENIED;
        unset($this->matchedPairing);
    }

    private function formatUserCode(string $rawCode): string
    {
        $normalized = substr(CompanionPairing::normalizeUserCode($rawCode), 0, CompanionPairing::CODE_LENGTH);

        if (strlen($normalized) <= 4) {
            return $normalized;
        }

        return substr($normalized, 0, 4).'-'.substr($normalized, 4);
    }
};
?>

<div class="w-full max-w-[540px] mx-auto px-3 sm:px-6 py-8 sm:py-16 flex flex-col items-center">
    @if ($outcome === 'approved')
        <section class="w-full bg-surface-card rounded-2xl border border-ghost shadow-ambient overflow-hidden">
            <div class="h-1 w-full bg-gradient-to-r from-brand to-brand-glow" aria-hidden="true"></div>

            <div class="p-6 sm:p-8 flex flex-col items-center text-center gap-4">
                <div class="size-12 rounded-full bg-emerald-50 dark:bg-emerald-950/60 border border-emerald-200/70 dark:border-emerald-800/60 text-emerald-600 dark:text-emerald-400 flex items-center justify-center">
                    <flux:icon.check-circle class="size-6" aria-hidden="true" />
                </div>

                <div>
                    <h1 class="font-headline font-bold text-xl text-ink tracking-tight">
                        {{ __('Computer paired') }}
                    </h1>
                    <p class="text-sm text-ink-muted mt-1.5">
                        {{ __('Computer paired. You can go back to your terminal.') }}
                    </p>
                </div>

                @if ($completedDeviceName)
                    <div class="w-full rounded-xl bg-surface-low border border-ghost px-4 py-3 flex items-center gap-3 text-left">
                        <div class="size-9 rounded-lg bg-surface-card border border-ghost flex items-center justify-center text-ink-muted shrink-0">
                            <flux:icon.computer-desktop class="size-5" aria-hidden="true" />
                        </div>
                        <div class="min-w-0">
                            <div class="font-headline font-semibold text-sm text-ink truncate">
                                {{ $completedDeviceName }}
                            </div>
                            <div class="text-xs text-ink-muted font-mono">
                                {{ __('Companion v:version · :platform', ['version' => $completedDeviceVersion, 'platform' => $completedDevicePlatform]) }}
                            </div>
                        </div>
                    </div>
                @endif

                <a
                    href="{{ route('integrations.edit') }}#computers"
                    wire:navigate
                    class="inline-flex items-center gap-1.5 text-sm font-semibold text-accent-content hover:underline min-h-11 px-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded-lg"
                >
                    <span>{{ __('Go to Your computers') }}</span>
                    <flux:icon.arrow-right class="size-4" aria-hidden="true" />
                </a>
            </div>
        </section>
    @elseif ($outcome === 'denied')
        <section class="w-full bg-surface-card rounded-2xl border border-ghost shadow-ambient overflow-hidden">
            <div class="h-1 w-full bg-gradient-to-r from-brand to-brand-glow" aria-hidden="true"></div>

            <div class="p-6 sm:p-8 flex flex-col items-center text-center gap-4">
                <div class="size-12 rounded-full bg-surface-low border border-ghost text-ink-muted flex items-center justify-center">
                    <flux:icon.x-circle class="size-6" aria-hidden="true" />
                </div>

                <div>
                    <h1 class="font-headline font-bold text-xl text-ink tracking-tight">
                        {{ __('Request denied') }}
                    </h1>
                    <p class="text-sm text-ink-muted mt-1.5">
                        {{ __('Request denied. The computer was not paired.') }}
                    </p>
                </div>

                <div class="flex flex-wrap items-center justify-center gap-3 pt-1">
                    <flux:button type="button" variant="filled" wire:click="changeCode" class="max-md:min-h-11">
                        {{ __('Enter another code') }}
                    </flux:button>

                    <a
                        href="{{ route('integrations.edit') }}#computers"
                        wire:navigate
                        class="inline-flex items-center gap-1.5 text-sm font-semibold text-accent-content hover:underline min-h-11 px-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded-lg"
                    >
                        <span>{{ __('Go to Your computers') }}</span>
                        <flux:icon.arrow-right class="size-4" aria-hidden="true" />
                    </a>
                </div>
            </div>
        </section>
    @else
        <section class="w-full bg-surface-card rounded-2xl border border-ghost shadow-ambient overflow-hidden">
            <div class="h-1 w-full bg-gradient-to-r from-brand to-brand-glow" aria-hidden="true"></div>

            <div class="p-5 sm:p-8 flex flex-col gap-6">
                <div class="flex items-start gap-4">
                    <div class="size-12 rounded-xl bg-brand-tint text-accent-content flex items-center justify-center shrink-0">
                        <flux:icon.computer-desktop class="size-6" aria-hidden="true" />
                    </div>

                    <div class="min-w-0">
                        <h1 class="font-headline font-bold text-xl text-ink tracking-tight">
                            {{ __('Pair a computer') }}
                        </h1>
                        <p class="text-sm text-ink-muted mt-1 leading-relaxed">
                            {{ __('Enter the 8-character code shown by the Keystone Companion on your computer.') }}
                        </p>
                    </div>
                </div>

                @if ($this->matchedPairing === null)
                    <form
                        wire:submit="lookup"
                        class="flex flex-col gap-4"
                        x-data="{
                            focused: false,
                            raw: $wire.entangle('code'),
                            get chars() {
                                return (this.raw || '').replace(/[^a-zA-Z0-9]/g, '').toUpperCase().slice(0, 8);
                            },
                            formatInput(event) {
                                const cleaned = event.target.value.replace(/[^a-zA-Z0-9]/g, '').toUpperCase().slice(0, 8);
                                const formatted = cleaned.length > 4 ? `${cleaned.slice(0, 4)}-${cleaned.slice(4)}` : cleaned;
                                event.target.value = formatted;
                                this.raw = formatted;
                            }
                        }"
                    >
                        <div class="flex flex-col gap-2">
                            <label for="pairing-code" class="text-[11px] font-semibold uppercase tracking-wider text-ink-muted">
                                {{ __('Pairing code') }}
                            </label>

                            <div
                                @class([
                                    'relative rounded-xl transition-shadow',
                                    'ring-2 ring-danger/40' => $errors->has('code'),
                                ])
                                :class="focused ? 'ring-2 ring-brand/30' : ''"
                            >
                                <div class="grid grid-cols-[repeat(4,minmax(0,1fr))_auto_repeat(4,minmax(0,1fr))] items-center gap-1 sm:gap-1.5 w-full max-w-[380px] mx-auto py-1" aria-hidden="true">
                                    @for ($slot = 0; $slot < 4; $slot++)
                                        <div
                                            class="h-11 sm:h-12 min-w-0 rounded-lg border bg-surface-low flex items-center justify-center font-mono font-bold text-base sm:text-lg text-ink transition-colors"
                                            :class="focused && chars.length === {{ $slot }} ? 'border-brand-strong bg-surface-card' : 'border-ghost'"
                                            x-text="chars[{{ $slot }}] || ''"
                                        ></div>
                                    @endfor

                                    <span class="text-ink-subtle font-bold text-base sm:text-lg px-0.5 text-center select-none">-</span>

                                    @for ($slot = 4; $slot < 8; $slot++)
                                        <div
                                            class="h-11 sm:h-12 min-w-0 rounded-lg border bg-surface-low flex items-center justify-center font-mono font-bold text-base sm:text-lg text-ink transition-colors"
                                            :class="focused && chars.length === {{ $slot }} ? 'border-brand-strong bg-surface-card' : 'border-ghost'"
                                            x-text="chars[{{ $slot }}] || ''"
                                        ></div>
                                    @endfor
                                </div>

                                <input
                                    id="pairing-code"
                                    name="code"
                                    type="text"
                                    wire:model="code"
                                    x-on:focus="focused = true"
                                    x-on:blur="focused = false"
                                    x-on:input="formatInput($event)"
                                    autocomplete="one-time-code"
                                    autocorrect="off"
                                    autocapitalize="characters"
                                    spellcheck="false"
                                    enterkeyhint="done"
                                    maxlength="11"
                                    aria-describedby="pairing-code-help @error('code') pairing-code-error @enderror"
                                    aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}"
                                    class="absolute inset-0 w-full h-full min-h-12 opacity-0 text-base font-mono uppercase tracking-widest cursor-text"
                                />
                            </div>

                            <p id="pairing-code-help" class="text-xs text-ink-muted">
                                {{ __('You can paste the code with or without the dash.') }}
                            </p>

                            @error('code')
                                <p id="pairing-code-error" role="alert" class="text-xs font-medium text-danger dark:text-red-400">
                                    {{ $message }}
                                </p>
                            @enderror
                        </div>

                        <flux:button type="submit" variant="primary" data-test="lookup-pairing-button" class="w-full min-h-11">
                            {{ __('Continue') }}
                        </flux:button>
                    </form>
                @else
                    @php
                        $pairing = $this->matchedPairing;
                        $codeParts = str_split($pairing->user_code, 4);
                    @endphp

                    <div class="flex flex-col gap-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-ink-muted">
                                {{ __('Pairing code') }}
                            </span>
                            <button
                                type="button"
                                wire:click="changeCode"
                                class="text-xs font-semibold text-accent-content hover:underline cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand rounded px-1"
                            >
                                {{ __('Change code') }}
                            </button>
                        </div>

                        <div class="grid grid-cols-[repeat(4,minmax(0,1fr))_auto_repeat(4,minmax(0,1fr))] items-center gap-1 sm:gap-1.5 w-full max-w-[380px] mx-auto py-1">
                            @foreach (str_split($codeParts[0] ?? '') as $character)
                                <div class="h-11 sm:h-12 min-w-0 rounded-lg border border-ghost bg-surface-low flex items-center justify-center font-mono font-bold text-base sm:text-lg text-ink">
                                    {{ $character }}
                                </div>
                            @endforeach

                            <span class="text-ink-subtle font-bold text-base sm:text-lg px-0.5 text-center select-none" aria-hidden="true">-</span>

                            @foreach (str_split($codeParts[1] ?? '') as $character)
                                <div class="h-11 sm:h-12 min-w-0 rounded-lg border border-ghost bg-surface-low flex items-center justify-center font-mono font-bold text-base sm:text-lg text-ink">
                                    {{ $character }}
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="rounded-xl border border-ghost bg-surface-low/60 p-4 sm:p-5 flex flex-col gap-4">
                        <div class="flex items-center gap-2 pb-3 border-b border-ghost">
                            <flux:icon.command-line class="size-4 text-ink-muted shrink-0" aria-hidden="true" />
                            <h2 class="font-headline font-semibold text-sm text-ink">
                                {{ __('This computer wants access to your account') }}
                            </h2>
                        </div>

                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-3 text-xs">
                            <div>
                                <dt class="text-[11px] font-medium text-ink-muted">{{ __('Name') }}</dt>
                                <dd class="text-ink font-semibold mt-0.5 break-words">{{ $pairing->device_name }}</dd>
                            </div>

                            <div>
                                <dt class="text-[11px] font-medium text-ink-muted">{{ __('Platform') }}</dt>
                                <dd class="text-ink font-medium mt-0.5">{{ $pairing->platformLabel() }}</dd>
                            </div>

                            <div>
                                <dt class="text-[11px] font-medium text-ink-muted">{{ __('Companion') }}</dt>
                                <dd class="text-ink font-mono mt-0.5">v{{ $pairing->companion_version }}</dd>
                            </div>

                            <div>
                                <dt class="text-[11px] font-medium text-ink-muted">{{ __('Requested') }}</dt>
                                <dd class="text-ink font-medium mt-0.5">{{ $pairing->created_at->diffForHumans() }}</dd>
                            </div>
                        </dl>

                        <div class="pt-3 border-t border-ghost flex items-start gap-2.5 text-xs leading-relaxed text-ink-muted">
                            <flux:icon.information-circle class="size-4 text-accent-content shrink-0 mt-0.5" aria-hidden="true" />
                            <p>
                                {{ __('It will be able to see your computer\'s status and receive jobs you start. It cannot read your password or other users\' data. You can revoke it anytime in Settings → Integrations.') }}
                            </p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <flux:button
                            type="button"
                            variant="primary"
                            icon="check"
                            wire:click="approve"
                            data-test="approve-pairing-button"
                            class="w-full min-h-11"
                        >
                            {{ __('Approve') }}
                        </flux:button>

                        <flux:button
                            type="button"
                            variant="filled"
                            wire:click="deny"
                            data-test="deny-pairing-button"
                            class="w-full min-h-11"
                        >
                            {{ __('Deny') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        </section>
    @endif

    <p class="text-xs text-ink-muted text-center mt-4 leading-relaxed">
        {{ __("Didn't start this? Click Deny. Codes expire after 10 minutes.") }}
    </p>
</div>
