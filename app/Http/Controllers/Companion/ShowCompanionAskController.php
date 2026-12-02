<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\ShowCompanionAskAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShowCompanionAskController extends Controller
{
    public function __invoke(Request $request, int $message, ShowCompanionAskAction $showAsk): JsonResponse
    {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        return response()->json([
            'ask' => $showAsk($device, $message),
        ]);
    }
}
