<?php

use App\Actions\Companion\PollCompanionPairingAction;
use App\Actions\Companion\StartCompanionPairingAction;
use App\Http\Controllers\Companion\CompanionMeController;
use App\Http\Controllers\Companion\PollCompanionPairingController;
use App\Http\Controllers\Companion\StartCompanionPairingController;
use App\Http\Middleware\AuthenticateCompanionDevice;
use Illuminate\Support\Facades\Route;

// Public stateless pairing endpoints (rate limited per IP / per device code).
Route::post('/pairings', StartCompanionPairingController::class)
    ->middleware('throttle:'.StartCompanionPairingAction::RATE_LIMITER_NAME)
    ->name('companion.pairings.store');

Route::post('/pairings/poll', PollCompanionPairingController::class)
    ->middleware('throttle:'.PollCompanionPairingAction::RATE_LIMITER_NAME)
    ->name('companion.pairings.poll');

// Authenticated companion endpoints (device Bearer token only).
Route::middleware(AuthenticateCompanionDevice::class)->group(function (): void {
    Route::get('/me', CompanionMeController::class)->name('companion.me');
});
