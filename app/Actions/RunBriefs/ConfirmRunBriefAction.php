<?php

namespace App\Actions\RunBriefs;

use App\Enums\RunBriefStatus;
use App\Exceptions\RunBriefs\EmptyRunBriefException;
use App\Exceptions\RunBriefs\RunBriefAlreadyConfirmedException;
use App\Exceptions\RunBriefs\RunBriefNotEditableException;
use App\Models\RunBrief;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ConfirmRunBriefAction
{
    public function __invoke(RunBrief $runBrief, User $user): RunBrief
    {
        Gate::forUser($user)->authorize('update', $runBrief->conversation);

        if ($runBrief->status === RunBriefStatus::Confirmed) {
            throw RunBriefAlreadyConfirmedException::forBrief($runBrief);
        }

        if ($runBrief->status !== RunBriefStatus::Draft) {
            throw RunBriefNotEditableException::make();
        }

        if (trim((string) $runBrief->content) === '') {
            throw EmptyRunBriefException::make();
        }

        $runBrief->update([
            'status' => RunBriefStatus::Confirmed,
            'confirmed_at' => now(),
            'error' => null,
        ]);

        return $runBrief->refresh();
    }
}
