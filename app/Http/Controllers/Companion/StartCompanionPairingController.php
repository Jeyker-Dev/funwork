<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\StartCompanionPairingAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Companion\StartCompanionPairingRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class StartCompanionPairingController extends Controller
{
    public function __invoke(
        StartCompanionPairingRequest $request,
        StartCompanionPairingAction $startPairing,
    ): JsonResponse {
        $started = $startPairing($request->toDto());

        return response()->json([
            'user_code' => $started->pairing->user_code,
            'device_code' => $started->plainDeviceCode,
            'verification_url' => $started->verificationUrl,
            'expires_in' => $started->expiresIn,
            'interval' => $started->interval,
        ], Response::HTTP_CREATED);
    }
}
