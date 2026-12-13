<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FetchAgentRunRepliesAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FetchAgentRunRepliesController extends Controller
{
    public function __invoke(
        Request $request,
        int $run,
        FetchAgentRunRepliesAction $fetchReplies,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        return response()->json($fetchReplies($device, $run));
    }
}
