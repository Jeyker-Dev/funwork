<?php

use App\Actions\Projects\UpdateInboxItemAction;
use App\Livewire\Forms\InboxItemForm;
use App\Models\InboxItem;
use Flux\Flux;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    public InboxItemForm $form;

    public ?InboxItem $item = null;

    #[On('open-edit-item-modal')]
    public function loadModal(?int $id = null): void
    {
        if (! $id) {
            return;
        }

        $item = InboxItem::findOrFail($id);
        $this->authorize('update', $item);

        $this->item = $item;
        $this->form->content = $item->content;
        $this->resetValidation();

        Flux::modal('edit-item-modal')->show();
    }

    public function save(UpdateInboxItemAction $updateInboxItem): void
    {
        if (! $this->item) {
            return;
        }

        $validated = $this->form->validate();

        $updateInboxItem($this->item, $validated['content']);

        $updatedId = $this->item->id;
        $this->item = null;
        $this->form->reset('content');

        Flux::toast(
            heading: 'Idea Updated',
            text: 'Your idea has been updated.',
            variant: 'success',
            duration: 3000,
        );

        Flux::modal('edit-item-modal')->close();

        $this->dispatch('item-updated', id: $updatedId);
    }
};
?>

<flux:modal name="edit-item-modal" class="min-w-[22rem] sm:w-lg">
    <form wire:submit="save" class="space-y-6">
        <div>
            <flux:heading size="lg">Edit Idea</flux:heading>
            <flux:text class="mt-2">
                Update the content of this inbox idea.
            </flux:text>
        </div>

        <flux:textarea
            label="Idea"
            wire:model="form.content"
            rows="4"
            placeholder="Write your idea..."
        />

        <div class="flex justify-end space-x-2 gap-2">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Save</flux:button>
        </div>
    </form>
</flux:modal>
