<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FinishCompanionAskAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\FinishCompanionAskRequest;
use Illuminate\Http\JsonResponse;

class FinishCompanionAskController extends Controller
{
    public function __invoke(
        FinishCompanionAskRequest $request,
        int $message,
        FinishCompanionAskAction $finishAsk,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $finishedMessage = $finishAsk($device, $message, $request->toDto());

        return response()->json([
            'message' => [
                'id' => $finishedMessage->id,
                'status' => $finishedMessage->status->value,
                'model' => $finishedMessage->model,
                'files_read' => $finishedMessage->files_read ?? [],
                'tools_used' => $finishedMessage->tools_used,
            ],
        ]);
    }
}
