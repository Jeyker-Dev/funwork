@props([
    'form',
    'statuses',
    'supersedingOptions',
    'currentStatus' => '',
])

@php
    $markdownFields = [
        [
            'key' => 'context',
            'label' => __('Context'),
            'model' => 'form.context',
            'placeholder' => 'What is the issue motivating this decision? (Markdown supported)',
            'previewHtml' => $form->previewHtml('context'),
        ],
        [
            'key' => 'decision',
            'label' => __('Decision'),
            'model' => 'form.decision',
            'placeholder' => 'What change are we proposing or have agreed to? (Markdown supported)',
            'previewHtml' => $form->previewHtml('decision'),
        ],
        [
            'key' => 'consequences',
            'label' => __('Consequences'),
            'model' => 'form.consequences',
            'placeholder' => 'What becomes easier or harder because of this change? (Markdown supported)',
            'previewHtml' => $form->previewHtml('consequences'),
        ],
    ];
@endphp

<div class="space-y-5">
    <flux:field>
        <flux:label>{{ __('Title') }}</flux:label>
        <flux:input wire:model="form.title" placeholder="e.g. Use PostgreSQL for primary storage" />
        <flux:error name="form.title" />
    </flux:field>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <flux:field>
            <flux:label>{{ __('Status') }}</flux:label>
            <flux:select wire:model.live="form.status">
                @foreach ($statuses as $status)
                    <flux:select.option :value="$status->value">{{ $status->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="form.status" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Decided Date') }}</flux:label>
            <flux:input type="date" wire:model="form.decidedAt" />
            <flux:error name="form.decidedAt" />
        </flux:field>
    </div>

    @if ($currentStatus === \App\Enums\DecisionStatus::Superseded->value)
        <flux:field>
            <flux:label>{{ __('Superseded By') }}</flux:label>
            <flux:select wire:model="form.supersededById" placeholder="{{ __('Select superseding decision...') }}">
                <flux:select.option value="">{{ __('Select superseding decision...') }}</flux:select.option>
                @foreach ($supersedingOptions as $option)
                    <flux:select.option :value="$option->id">{{ $option->code }}: {{ $option->title }}</flux:select.option>
                @endforeach
            </flux:select>
            @if ($supersedingOptions->isEmpty())
                <flux:description>{{ __('No other decisions exist in this project yet.') }}</flux:description>
            @endif
            <flux:error name="form.supersededById" />
        </flux:field>
    @endif

    @foreach ($markdownFields as $field)
        <div
            wire:key="decision-field-{{ $field['key'] }}"
            x-data="{
                mode: 'write',
                hasPendingSync: false,
                init() {
                    this.$wire.$hook('commit', ({ succeed }) => {
                        succeed(() => {
                            this.hasPendingSync = false;
                        });
                    });

                    this.$watch('mode', async (value) => {
                        if (value === 'preview' && this.hasPendingSync) {
                            this.hasPendingSync = false;
                            await this.$wire.$commit();
                        }
                    });
                },
            }"
            @decision-editor-reset.window="mode = 'write'; hasPendingSync = false"
            class="space-y-2 min-w-0"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:label for="decision-{{ $field['key'] }}">{{ $field['label'] }}</flux:label>

                <div wire:ignore>
                    <flux:radio.group
                        variant="segmented"
                        size="sm"
                        x-model="mode"
                        name="decision-mode-{{ $field['key'] }}"
                        aria-label="{{ $field['label'] }} {{ __('mode') }}"
                    >
                        <flux:radio value="write" icon="pencil-square" checked>{{ __('Write') }}</flux:radio>
                        <flux:radio value="preview" icon="eye">{{ __('Preview') }}</flux:radio>
                    </flux:radio.group>
                </div>
            </div>

            <div x-show="mode === 'write'">
                <flux:textarea
                    id="decision-{{ $field['key'] }}"
                    wire:model="{{ $field['model'] }}"
                    @input="hasPendingSync = true"
                    rows="8"
                    placeholder="{{ $field['placeholder'] }}"
                />
            </div>

            <div
                x-show="mode === 'preview'"
                x-cloak
                style="display: none;"
                data-decision-preview="{{ $field['key'] }}"
                class="min-h-[12.5rem] max-h-80 overflow-y-auto rounded-xl border border-ghost bg-surface-low/50 p-4 min-w-0 w-full overflow-x-hidden"
            >
                @if (blank($field['previewHtml']->toHtml()))
                    <p class="text-sm leading-relaxed text-ink-subtle italic">{{ __('Nothing to preview') }}</p>
                @else
                    <div class="markdown-content min-w-0">{!! $field['previewHtml'] !!}</div>
                @endif
            </div>

            <flux:error name="{{ $field['model'] }}" />
        </div>
    @endforeach
</div>
