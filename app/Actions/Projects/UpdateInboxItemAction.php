<?php

namespace App\Actions\Projects;

use App\Models\InboxItem;
use Illuminate\Support\Facades\Gate;

class UpdateInboxItemAction
{
    public function __invoke(InboxItem $item, string $content): void
    {
        Gate::authorize('update', $item);

        $item->update([
            'content' => $content,
        ]);
    }
}
