<?php

namespace App\Http\Controllers\Companion;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Models\CompanionJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ListCompanionJobsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $device = AuthenticateCompanionDevice::deviceFrom($request);

        $jobs = CompanionJob::query()
            ->pendingUnexpiredForDevice($device)
            ->orderBy('id')
            ->limit(CompanionJob::MAX_PENDING_LISTED)
            ->get(['id', 'type', 'payload', 'status', 'expires_at', 'created_at'])
            ->map(static fn (CompanionJob $job): array => $job->toCompanionArray())
            ->values()
            ->all();

        return response()->json([
            'poll_interval' => CompanionJob::POLL_INTERVAL_SECONDS,
            'jobs' => $jobs,
        ]);
    }
}
