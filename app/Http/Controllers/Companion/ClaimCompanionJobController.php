<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\ClaimCompanionJobAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClaimCompanionJobController extends Controller
{
    public function __invoke(
        Request $request,
        int $job,
        ClaimCompanionJobAction $claimJob,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $claimedJob = $claimJob($device, $job);

        return response()->json([
            'job' => $claimedJob->toCompanionArray(),
        ]);
    }
}
