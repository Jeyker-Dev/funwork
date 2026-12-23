@php
    $appliedPlanChanges = $message->appliedPlanChanges();
    $pendingPlanConfirmations = $message->pendingPlanConfirmations();
    $isPlanChangeUndone = $message->isPlanChangeUndone();
@endphp

@if (filled($message->plan_warning))
    <flux:callout
        variant="warning"
        icon="exclamation-triangle"
        inline
        data-test="ask-plan-warning-{{ $message->id }}"
    >
        <flux:callout.text>
            {{ $message->plan_warning }}
        </flux:callout.text>
    </flux:callout>
@endif

@if ($appliedPlanChanges !== [])
    @if ($isPlanChangeUndone)
        <p
            data-test="ask-plan-undone-{{ $message->id }}"
            class="inline-flex items-center gap-1.5 text-xs text-ink-muted"
        >
            <flux:icon.arrow-uturn-left variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
            <span>{{ __('Plan changes undone.') }}</span>
        </p>
    @else
        <div
            data-test="ask-plan-applied-{{ $message->id }}"
            class="rounded-xl border border-ghost bg-surface-low/60 dark:bg-surface-low px-3.5 py-2.5 space-y-2 min-w-0"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 min-w-0">
                <div class="flex items-center gap-2 min-w-0">
                    <flux:icon.clipboard-document-check variant="micro" class="size-4 text-accent-content shrink-0" aria-hidden="true" />
                    <span class="text-xs font-medium text-ink">
                        {{ trans_choice('Plan updated (:count step)|Plan updated (:count steps)', count($appliedPlanChanges), ['count' => count($appliedPlanChanges)]) }}
                    </span>
                </div>

                <flux:button
                    type="button"
                    size="xs"
                    variant="outline"
                    icon="arrow-uturn-left"
                    wire:click="undoPlanChanges({{ $message->id }})"
                    data-test="undo-ask-plan-{{ $message->id }}"
                    class="bg-surface-card! max-md:min-h-11 shrink-0"
                >
                    {{ __('Undo') }}
                </flux:button>
            </div>

            <ul class="space-y-1 text-xs text-ink-muted">
                @foreach ($appliedPlanChanges as $change)
                    @php
                        $nextStatus = \App\Enums\TaskStepStatus::tryFrom((string) ($change['next_status'] ?? ''));
                        $previousStatus = isset($change['previous_status']) && is_string($change['previous_status'])
                            ? \App\Enums\TaskStepStatus::tryFrom($change['previous_status'])
                            : null;
                    @endphp
                    <li class="flex flex-wrap items-center justify-between gap-2 min-w-0">
                        <span class="font-medium text-ink min-w-0 break-words">{{ $change['title'] ?? '' }}</span>
                        <span class="text-[11px] text-ink-muted shrink-0">
                            @if (($change['action'] ?? null) === \App\Actions\AiConversations\ApplyAskPlanBlockAction::ACTION_CREATED)
                                {{ __('Added (:status)', ['status' => __($nextStatus?->label() ?? 'Pending')]) }}
                            @else
                                {{ __($previousStatus?->label() ?? '') }} → {{ __($nextStatus?->label() ?? '') }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
@endif

@if ($pendingPlanConfirmations !== [])
    <div
        data-test="ask-plan-confirmation-{{ $message->id }}"
        class="rounded-xl border border-amber-200 bg-amber-50/80 dark:border-amber-800/80 dark:bg-amber-950/40 px-3.5 py-2.5 space-y-2.5 min-w-0"
    >
        <div class="flex items-start gap-2 min-w-0">
            <flux:icon.shield-exclamation variant="micro" class="size-4 text-amber-700 dark:text-amber-300 shrink-0 mt-0.5" aria-hidden="true" />
            <p class="text-xs font-medium text-amber-900 dark:text-amber-200 leading-relaxed">
                {{ __('Steps already marked done by a run were not changed. Confirm to apply:') }}
            </p>
        </div>

        <ul class="space-y-2">
            @foreach ($pendingPlanConfirmations as $pendingChange)
                @php
                    $pendingStepId = (int) ($pendingChange['step_id'] ?? 0);
                    $proposedStatus = \App\Enums\TaskStepStatus::tryFrom((string) ($pendingChange['proposed_status'] ?? ''));
                @endphp
                <li
                    wire:key="ask-plan-confirm-{{ $message->id }}-{{ $pendingStepId }}"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200/80 bg-surface-card dark:border-amber-900/60 px-3 py-2 min-w-0"
                >
                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-medium text-ink break-words">{{ $pendingChange['title'] ?? '' }}</p>
                        <p class="text-[11px] text-ink-muted">
                            {{ __('Done') }} → {{ __($proposedStatus?->label() ?? '') }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                        <flux:button
                            type="button"
                            size="xs"
                            variant="ghost"
                            wire:click="dismissPlanStepChange({{ $message->id }}, {{ $pendingStepId }})"
                            data-test="dismiss-plan-step-{{ $message->id }}-{{ $pendingStepId }}"
                            class="max-md:min-h-11"
                        >
                            {{ __('Keep done') }}
                        </flux:button>

                        <flux:button
                            type="button"
                            size="xs"
                            variant="outline"
                            wire:click="confirmPlanStepChange({{ $message->id }}, {{ $pendingStepId }})"
                            data-test="confirm-plan-step-{{ $message->id }}-{{ $pendingStepId }}"
                            class="max-md:min-h-11"
                        >
                            {{ __('Confirm change') }}
                        </flux:button>
                    </div>
                </li>
            @endforeach
        </ul>
    </div>
@endif
