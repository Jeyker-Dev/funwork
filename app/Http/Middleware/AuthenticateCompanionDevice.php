<?php

namespace App\Http\Middleware;

use App\Models\CompanionDevice;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCompanionDevice
{
    public const string DEVICE_ATTRIBUTE = 'companion_device';

    /**
     * Authenticate an incoming companion API request with a Bearer device token.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();

        if (! is_string($plainTextToken)) {
            return $this->unauthorizedResponse();
        }

        $plainTextToken = trim($plainTextToken);

        if ($plainTextToken === '' || ! CompanionDevice::hasValidTokenPrefix($plainTextToken)) {
            return $this->unauthorizedResponse();
        }

        $device = CompanionDevice::with('user')
            ->where('token_hash', CompanionDevice::hashToken($plainTextToken))
            ->first();

        if ($device === null || $device->isRevoked() || $device->user === null) {
            return $this->unauthorizedResponse();
        }

        $request->attributes->set(self::DEVICE_ATTRIBUTE, $device);
        $request->setUserResolver(static fn () => $device->user);

        return $next($request);
    }

    public static function deviceFrom(Request $request): CompanionDevice
    {
        $device = $request->attributes->get(self::DEVICE_ATTRIBUTE);

        if (! $device instanceof CompanionDevice) {
            throw new RuntimeException('Companion device was not attached to the request.');
        }

        return $device;
    }

    private function unauthorizedResponse(): Response
    {
        return response()->json([
            'message' => 'Unauthenticated.',
        ], Response::HTTP_UNAUTHORIZED);
    }
}
