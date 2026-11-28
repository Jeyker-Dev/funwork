<?php

namespace App\Http\Controllers\Companion;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompanionMeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $user = $request->user();

        return response()->json([
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'platform' => $device->platform,
                'version' => $device->companion_version,
            ],
            'user' => [
                'display_name' => $user->display_name,
            ],
        ]);
    }
}
