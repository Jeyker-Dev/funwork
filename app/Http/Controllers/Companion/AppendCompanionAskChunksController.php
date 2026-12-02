<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\AppendCompanionAskChunksAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\AppendCompanionAskChunksRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class AppendCompanionAskChunksController extends Controller
{
    public function __invoke(
        AppendCompanionAskChunksRequest $request,
        int $message,
        AppendCompanionAskChunksAction $appendChunks,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $result = $appendChunks($device, $message, $request->chunksPayload());

        return response()->json($result, Response::HTTP_CREATED);
    }
}
