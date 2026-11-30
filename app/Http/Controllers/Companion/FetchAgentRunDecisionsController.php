<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FetchAgentRunDecisionsAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FetchAgentRunDecisionsController extends Controller
{
    public function __invoke(
        Request $request,
        int $run,
        FetchAgentRunDecisionsAction $fetchDecisions,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        return response()->json($fetchDecisions($device, $run));
    }
}
