<?php

namespace App\Http\Controllers\Companion;

use App\Exceptions\Companion\AgentRunNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Models\AgentRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShowAgentRunController extends Controller
{
    public function __invoke(Request $request, int $run): JsonResponse
    {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        $agentRun = AgentRun::query()
            ->with('task.steps')
            ->whereKey($run)
            ->where('companion_device_id', $device->id)
            ->first();

        if ($agentRun === null) {
            throw AgentRunNotFoundException::make();
        }

        return response()->json([
            'run' => $agentRun->toCompanionRunArray(),
        ]);
    }
}
