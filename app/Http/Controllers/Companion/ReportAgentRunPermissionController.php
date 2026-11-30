<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\ReportAgentRunPermissionAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\ReportAgentRunPermissionRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ReportAgentRunPermissionController extends Controller
{
    public function __invoke(
        ReportAgentRunPermissionRequest $request,
        int $run,
        ReportAgentRunPermissionAction $reportPermission,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $permission = $reportPermission($device, $run, $request->toDto());

        return response()->json([
            'permission' => [
                'id' => $permission->id,
                'acp_request_id' => $permission->acp_request_id,
                'title' => $permission->title,
                'kind' => $permission->kind,
                'options' => $permission->options,
                'status' => $permission->status->value,
                'expires_at' => $permission->expires_at->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }
}
