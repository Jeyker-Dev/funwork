<?php

namespace App\Http\Controllers\Companion;

use App\Actions\Companion\ReportAskPermissionAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Requests\Companion\ReportAskPermissionRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ReportAskPermissionController extends Controller
{
    public function __invoke(
        ReportAskPermissionRequest $request,
        int $message,
        ReportAskPermissionAction $reportPermission,
    ): JsonResponse {
        $device = AuthenticateCompanionDevice::deviceFrom($request);
        $permission = $reportPermission($device, $message, $request->toDto());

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
