<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\AppendAgentRunEventsRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class AppendAgentRunEventsController extends Controller
{
    public function __invoke(
        AppendAgentRunEventsRequest $request,
        int $run,
        AppendAgentRunEventsAction $appendEvents,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $result = $appendEvents($device, $run, $request->eventsPayload());

        return response()->json([
            'appended' => $result['appended'],
            'last_sequence' => $result['last_sequence'],
            'run_status' => $result['run_status']->value,
        ], Response::HTTP_CREATED);
    }
}
