<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\FailCompanionJobAction;
use App\Exceptions\Companion\CompanionJobNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\FailCompanionJobRequest;
use App\Models\CompanionJob;
use Illuminate\Http\JsonResponse;

class FailCompanionJobController extends Controller
{
    public function __invoke(
        FailCompanionJobRequest $request,
        int $job,
        FailCompanionJobAction $failJob,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        $companionJob = CompanionJob::query()
            ->whereKey($job)
            ->where('companion_device_id', $device->id)
            ->first();

        if ($companionJob === null) {
            throw CompanionJobNotFoundException::make();
        }

        $failedJob = $failJob($device, $companionJob, $request->reason(), $request->errorCode());

        return response()->json([
            'job' => $failedJob->toCompanionArray(),
        ]);
    }
}
