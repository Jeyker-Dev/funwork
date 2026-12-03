<?php

use App\Exceptions\BusinessRuleException;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Http\Middleware\ForceJsonResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function (): void {
            Route::middleware(SubstituteBindings::class)
                ->group(__DIR__.'/../routes/webhooks.php');

            Route::prefix('api/companion')
                ->middleware([ForceJsonResponse::class, SubstituteBindings::class])
                ->group(__DIR__.'/../routes/companion.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app is only reachable through the Caddy proxy on the internal network,
        // so its X-Forwarded-* headers are trusted to detect HTTPS and the client IP.
        $middleware->trustProxies(at: '*');
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticateCompanionDevice::class);
        $middleware->preventRequestForgery(except: [
            'webhooks/github/repository-connections/*',
        ]);
        $middleware->trimStrings(except: [
            static fn (Request $request): bool => $request->is('api/companion/asks/*/chunks'),
        ]);
        $middleware->convertEmptyStringsToNull(except: [
            static fn (Request $request): bool => $request->is('api/companion/asks/*/chunks'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(BusinessRuleException::class);
    })->create();
