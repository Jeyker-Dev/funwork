<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\MarkAgentRunWaitingAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Resources\Companion\AgentRunWaitingResource;
use Illuminate\Http\Request;

class MarkAgentRunWaitingController extends Controller
{
    public function __invoke(
        Request $request,
        int $run,
        MarkAgentRunWaitingAction $markWaiting,
    ): AgentRunWaitingResource {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $waitingRun = $markWaiting($device, $run);

        return new AgentRunWaitingResource($waitingRun);
    }
}
