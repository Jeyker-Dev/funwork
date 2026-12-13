<?php

namespace App\Actions\RunBriefs;

use App\Enums\RunBriefStatus;
use App\Exceptions\RunBriefs\EmptyRunBriefException;
use App\Exceptions\RunBriefs\RunBriefAlreadyConfirmedException;
use App\Exceptions\RunBriefs\RunBriefNotEditableException;
use App\Models\RunBrief;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class EditRunBriefDraftAction
{
    public function __invoke(RunBrief $runBrief, User $user, string $content): RunBrief
    {
        Gate::forUser($user)->authorize('update', $runBrief->conversation);

        if ($runBrief->status === RunBriefStatus::Confirmed) {
            throw RunBriefAlreadyConfirmedException::forBrief($runBrief);
        }

        if ($runBrief->status !== RunBriefStatus::Draft) {
            throw RunBriefNotEditableException::make();
        }

        $trimmed = trim($content);

        if ($trimmed === '') {
            throw EmptyRunBriefException::make();
        }

        $runBrief->update([
            'content' => $trimmed,
            'error' => null,
        ]);

        return $runBrief->refresh();
    }
}
