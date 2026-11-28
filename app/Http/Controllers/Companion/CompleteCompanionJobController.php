<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\CompleteCompanionJobAction;
use App\Exceptions\Companion\CompanionJobNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\CompleteCompanionJobRequest;
use App\Models\CompanionJob;
use Illuminate\Http\JsonResponse;

class CompleteCompanionJobController extends Controller
{
    public function __invoke(
        CompleteCompanionJobRequest $request,
        int $job,
        CompleteCompanionJobAction $completeJob,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        $companionJob = CompanionJob::query()
            ->whereKey($job)
            ->where('companion_device_id', $device->id)
            ->first();

        if ($companionJob === null) {
            throw CompanionJobNotFoundException::make();
        }

        $completedJob = $completeJob($device, $companionJob, $request->resultPayload());

        return response()->json([
            'job' => $completedJob->toCompanionArray(),
        ]);
    }
}
