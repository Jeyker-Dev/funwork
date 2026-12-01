<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FinishAgentRunAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\FinishAgentRunRequest;
use Illuminate\Http\JsonResponse;

class FinishAgentRunController extends Controller
{
    public function __invoke(
        FinishAgentRunRequest $request,
        int $run,
        FinishAgentRunAction $finishRun,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $finishedRun = $finishRun($device, $run, $request->toDto());

        return response()->json([
            'run' => [
                'id' => $finishedRun->id,
                'status' => $finishedRun->status->value,
                'stop_reason' => $finishedRun->stop_reason,
                'branch_name' => $finishedRun->branch_name,
                'finished_at' => $finishedRun->finished_at?->toIso8601String(),
            ],
        ]);
    }
}
