<?php

use App\Actions\Companion\AppendAgentRunEventsAction;
use App\Actions\Companion\PollCompanionPairingAction;
use App\Actions\Companion\RecordCompanionHeartbeatAction;
use App\Actions\Companion\StartCompanionPairingAction;
use App\Http\Controllers\Companion\AppendAgentRunEventsController;
use App\Http\Controllers\Companion\AppendCompanionAskChunksController;
use App\Http\Controllers\Companion\ClaimCompanionJobController;
use App\Http\Controllers\Companion\CompanionHeartbeatController;
use App\Http\Controllers\Companion\CompanionMeController;
use App\Http\Controllers\Companion\CompleteCompanionJobController;
use App\Http\Controllers\Companion\FailCompanionJobController;
use App\Http\Controllers\Companion\FetchAgentRunDecisionsController;
use App\Http\Controllers\Companion\FetchAgentRunRepliesController;
use App\Http\Controllers\Companion\FetchAskDecisionsController;
use App\Http\Controllers\Companion\FinishAgentRunController;
use App\Http\Controllers\Companion\FinishCompanionAskController;
use App\Http\Controllers\Companion\FinishRunBriefDraftController;
use App\Http\Controllers\Companion\ListCompanionJobsController;
use App\Http\Controllers\Companion\MarkAgentRunWaitingController;
use App\Http\Controllers\Companion\PollCompanionPairingController;
use App\Http\Controllers\Companion\ReportAgentRunPermissionController;
use App\Http\Controllers\Companion\ReportAskPermissionController;
use App\Http\Controllers\Companion\ShowAgentRunController;
use App\Http\Controllers\Companion\ShowCompanionAskController;
use App\Http\Controllers\Companion\StartCompanionPairingController;
use App\Http\Middleware\AuthenticateCompanionDevice;
use App\Models\CompanionJob;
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

    Route::post('/heartbeat', CompanionHeartbeatController::class)
        ->middleware('throttle:'.RecordCompanionHeartbeatAction::RATE_LIMITER_NAME)
        ->name('companion.heartbeat');

    Route::middleware('throttle:'.CompanionJob::RATE_LIMITER_NAME)->group(function (): void {
        Route::get('/jobs', ListCompanionJobsController::class)
            ->name('companion.jobs.index');

        Route::post('/jobs/{job}/claim', ClaimCompanionJobController::class)
            ->whereNumber('job')
            ->name('companion.jobs.claim');

        Route::post('/jobs/{job}/complete', CompleteCompanionJobController::class)
            ->whereNumber('job')
            ->name('companion.jobs.complete');

        Route::post('/jobs/{job}/fail', FailCompanionJobController::class)
            ->whereNumber('job')
            ->name('companion.jobs.fail');

        Route::post('/run-briefs/{runBrief}/finish', FinishRunBriefDraftController::class)
            ->whereNumber('runBrief')
            ->name('companion.run-briefs.finish');
    });

    Route::middleware('throttle:'.AppendAgentRunEventsAction::RATE_LIMITER_NAME)->group(function (): void {
        Route::get('/runs/{run}', ShowAgentRunController::class)
            ->whereNumber('run')
            ->name('companion.runs.show');

        Route::post('/runs/{run}/events', AppendAgentRunEventsController::class)
            ->whereNumber('run')
            ->name('companion.runs.events.store');

        Route::post('/runs/{run}/permissions', ReportAgentRunPermissionController::class)
            ->whereNumber('run')
            ->name('companion.runs.permissions.store');

        Route::get('/runs/{run}/permissions/decisions', FetchAgentRunDecisionsController::class)
            ->whereNumber('run')
            ->name('companion.runs.permissions.decisions');

        Route::post('/runs/{run}/waiting', MarkAgentRunWaitingController::class)
            ->whereNumber('run')
            ->name('companion.runs.waiting');

        Route::get('/runs/{run}/replies', FetchAgentRunRepliesController::class)
            ->whereNumber('run')
            ->name('companion.runs.replies');

        Route::post('/runs/{run}/finish', FinishAgentRunController::class)
            ->whereNumber('run')
            ->name('companion.runs.finish');

        Route::get('/asks/{message}', ShowCompanionAskController::class)
            ->whereNumber('message')
            ->name('companion.asks.show');

        Route::post('/asks/{message}/chunks', AppendCompanionAskChunksController::class)
            ->whereNumber('message')
            ->name('companion.asks.chunks.store');

        Route::post('/asks/{message}/permissions', ReportAskPermissionController::class)
            ->whereNumber('message')
            ->name('companion.asks.permissions.store');

        Route::get('/asks/{message}/permissions/decisions', FetchAskDecisionsController::class)
            ->whereNumber('message')
            ->name('companion.asks.permissions.decisions');

        Route::post('/asks/{message}/finish', FinishCompanionAskController::class)
            ->whereNumber('message')
            ->name('companion.asks.finish');
    });
});
