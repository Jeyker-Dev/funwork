<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FetchAskDecisionsAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FetchAskDecisionsController extends Controller
{
    public function __invoke(
        Request $request,
        int $message,
        FetchAskDecisionsAction $fetchDecisions,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        return response()->json($fetchDecisions($device, $message));
    }
}
