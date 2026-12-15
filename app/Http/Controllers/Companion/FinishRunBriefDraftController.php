<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FinishRunBriefDraftAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\FinishRunBriefDraftRequest;
use Illuminate\Http\JsonResponse;

class FinishRunBriefDraftController extends Controller
{
    public function __invoke(
        FinishRunBriefDraftRequest $request,
        int $runBrief,
        FinishRunBriefDraftAction $finishDraft,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $finishedBrief = $finishDraft($device, $runBrief, $request->toDto());

        return response()->json([
            'run_brief' => [
                'id' => $finishedBrief->id,
                'status' => $finishedBrief->status->value,
            ],
        ]);
    }
}
