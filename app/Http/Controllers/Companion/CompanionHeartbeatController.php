<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\RecordCompanionHeartbeatAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\CompanionHeartbeatRequest;
use Illuminate\Http\JsonResponse;

class CompanionHeartbeatController extends Controller
{
    public function __invoke(
        CompanionHeartbeatRequest $request,
        RecordCompanionHeartbeatAction $recordHeartbeat,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $heartbeatResult = $recordHeartbeat($device, $request->toDto());

        return response()->json($heartbeatResult->toResponseArray());
    }
}
