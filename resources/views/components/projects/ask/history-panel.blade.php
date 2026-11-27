@props([
    'conversations',
    'activeConversationId' => null,
    'renamingConversationId' => null,
    'keyPrefix' => 'desktop',
])

<div class="flex flex-col h-full min-h-0">
    <div class="p-4 border-b border-ghost flex flex-col gap-3 shrink-0">
        <div class="flex items-center justify-between gap-2 pe-8 lg:pe-0">
            <h2 class="font-headline font-semibold text-sm text-ink">
                {{ __('Conversations') }}
            </h2>
        </div>

        <flux:button
            type="button"
            size="sm"
            variant="primary"
            icon="plus"
            wire:click="newChat"
            data-test="new-chat-{{ $keyPrefix }}"
            class="w-full justify-center max-md:min-h-11"
        >
            {{ __('New chat') }}
        </flux:button>
    </div>

    <div class="flex-1 overflow-y-auto p-2.5 flex flex-col gap-1">
        @forelse ($conversations as $conversation)
            @php
                $isActive = $activeConversationId === $conversation->id;
                $isRenaming = $renamingConversationId === $conversation->id;
            @endphp

            <div
                wire:key="ask-history-{{ $keyPrefix }}-{{ $conversation->id }}"
                @class([
                    'group rounded-xl transition-colors',
                    'bg-brand-tint/70 dark:bg-surface-high border border-brand/25' => $isActive,
                    'hover:bg-surface-low/80 border border-transparent' => ! $isActive,
                ])
            >
                @if ($isRenaming)
                    <form wire:submit="saveRename" class="p-2 flex flex-col gap-2">
                        <flux:field>
                            <flux:label class="sr-only">{{ __('Conversation title') }}</flux:label>
                            <flux:input
                                wire:model="renameTitle"
                                size="sm"
                                :placeholder="__('Conversation title')"
                                autofocus
                            />
                            <flux:error name="renameTitle" />
                        </flux:field>

                        <div class="flex items-center justify-end gap-1.5">
                            <flux:button type="button" size="xs" variant="ghost" wire:click="cancelRename" class="max-md:min-h-9">
                                {{ __('Cancel') }}
                            </flux:button>
                            <flux:button type="submit" size="xs" variant="primary" class="max-md:min-h-9">
                                {{ __('Save') }}
                            </flux:button>
                        </div>
                    </form>
                @else
                    <div class="flex items-center gap-1 p-1.5">
                        <button
                            type="button"
                            wire:click="selectConversation({{ $conversation->id }})"
                            class="flex-1 min-w-0 text-left px-2.5 py-2 min-h-10 rounded-lg cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand"
                        >
                            <div @class([
                                'text-sm truncate',
                                'font-semibold text-ink' => $isActive,
                                'font-medium text-ink' => ! $isActive,
                            ])>
                                {{ $conversation->title ?: __('New conversation') }}
                            </div>
                            <div class="text-[11px] text-ink-muted mt-0.5">
                                {{ $conversation->updated_at?->diffForHumans() }}
                            </div>
                        </button>

                        <flux:dropdown position="bottom" align="end">
                            <flux:button
                                type="button"
                                size="xs"
                                variant="ghost"
                                icon="ellipsis-vertical"
                                aria-label="{{ __('Conversation options') }}"
                                class="shrink-0 max-md:min-h-10 max-md:min-w-10"
                            />

                            <flux:menu>
                                <flux:menu.item
                                    icon="pencil"
                                    wire:click="startRename({{ $conversation->id }})"
                                    data-test="rename-conversation-{{ $conversation->id }}"
                                >
                                    {{ __('Rename') }}
                                </flux:menu.item>

                                <flux:menu.item
                                    variant="danger"
                                    icon="trash"
                                    wire:click="confirmDelete({{ $conversation->id }})"
                                    data-test="delete-conversation-{{ $conversation->id }}"
                                >
                                    {{ __('Delete') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                @endif
            </div>
        @empty
            <div class="px-3 py-8 text-center">
                <p class="text-xs text-ink-muted">
                    {{ __('No conversations yet. Ask a question to start.') }}
                </p>
            </div>
        @endforelse
    </div>
</div>
