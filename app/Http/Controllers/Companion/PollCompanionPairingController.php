<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\PollCompanionPairingAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Companion\PollCompanionPairingRequest;
use Illuminate\Http\JsonResponse;

class PollCompanionPairingController extends Controller
{
    public function __invoke(
        PollCompanionPairingRequest $request,
        PollCompanionPairingAction $pollPairing,
    ): JsonResponse {
        $pollResult = $pollPairing($request->deviceCode());

        return response()->json($pollResult->toResponseArray());
    }
}
