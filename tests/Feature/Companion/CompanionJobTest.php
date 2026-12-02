<?php

use App\Actions\Companion\CreateCompanionPingJobAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Console\Commands\ExpireCompanionJobsCommand;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Exceptions\Companion\CompanionDeviceRevokedException;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

it('allows only the device owner to create a Ping job and stores only ids in payload', function () {
    $this->freezeSecond();

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    expect(fn () => app(CreateCompanionPingJobAction::class)($otherUser, $device))
        ->toThrow(AuthorizationException::class);

    expect(CompanionJob::query()->count())->toBe(0);

    $job = app(CreateCompanionPingJobAction::class)($owner, $device);

    expect($job->companion_device_id)->toBe($device->id)
        ->and($job->user_id)->toBe($owner->id)
        ->and($job->type)->toBe(CompanionJobType::Ping)
        ->and($job->payload)->toBe(['device_id' => $device->id])
        ->and($job->status)->toBe(CompanionJobStatus::Pending)
        ->and($job->expires_at->equalTo(now()->addSeconds(CompanionJob::PENDING_TTL_SECONDS)))->toBeTrue();
});

it('rejects creating a Ping job for a revoked device', function () {
    $owner = User::factory()->create();
    $device = CompanionDevice::factory()->for($owner)->create();

    app(RevokeCompanionDeviceAction::class)($owner, $device);

    expect(fn () => app(CreateCompanionPingJobAction::class)($owner, $device->fresh()))
        ->toThrow(CompanionDeviceRevokedException::class);

    expect(CompanionJob::query()->count())->toBe(0);
});

it('claims a pending job atomically for its own device and rejects a second claim with 409', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()->for($user)->withPlainTextToken($plainToken)->create();

    $job = app(CreateCompanionPingJobAction::class)($user, $device);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.claim', ['job' => $job->id]))
        ->assertSuccessful()
        ->assertJsonPath('job.id', $job->id)
        ->assertJsonPath('job.status', CompanionJobStatus::Claimed->value)
        ->assertJsonPath('job.type', CompanionJobType::Ping->value)
        ->assertJsonPath('job.payload', ['device_id' => $device->id]);

    $freshJob = $job->fresh();
    expect($freshJob->status)->toBe(CompanionJobStatus::Claimed)
        ->and($freshJob->claimed_at->equalTo(now()))->toBeTrue();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.claim', ['job' => $job->id]))
        ->assertConflict();
});

it('returns 404 when a device attempts to claim, complete, or fail another device job', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $deviceA = CompanionDevice::factory()->for($userA)->create();
    $tokenB = CompanionDevice::generatePlainTextToken();
    CompanionDevice::factory()->for($userB)->withPlainTextToken($tokenB)->create();

    $pendingJobA = app(CreateCompanionPingJobAction::class)($userA, $deviceA);
    $claimedJobA = CompanionJob::factory()->for($deviceA)->for($userA)->claimed()->create();

    $otherDeviceClaim = $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->postJson(route('companion.jobs.claim', ['job' => $pendingJobA->id]))
        ->assertNotFound();

    $missingJobClaim = $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->postJson(route('companion.jobs.claim', ['job' => 999999]))
        ->assertNotFound();

    expect($otherDeviceClaim->json())->toBe($missingJobClaim->json());

    $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->postJson(route('companion.jobs.complete', ['job' => $claimedJobA->id]), [
            'result' => ['pong' => true],
        ])
        ->assertNotFound();

    $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->postJson(route('companion.jobs.fail', ['job' => $claimedJobA->id]), [
            'reason' => 'Not yours',
        ])
        ->assertNotFound();

    expect($pendingJobA->fresh()->status)->toBe(CompanionJobStatus::Pending)
        ->and($claimedJobA->fresh()->status)->toBe(CompanionJobStatus::Claimed);
});

it('marks unclaimed jobs expired after 2 minutes and prevents claiming them', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()->for($user)->withPlainTextToken($plainToken)->create();

    $job = app(CreateCompanionPingJobAction::class)($user, $device);

    $this->travel(CompanionJob::PENDING_TTL_SECONDS + 1)->seconds();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.claim', ['job' => $job->id]))
        ->assertConflict();

    expect($job->fresh()->status)->toBe(CompanionJobStatus::Expired)
        ->and($job->fresh()->claimed_at)->toBeNull();
});

it('expires stale pending jobs via the scheduled command without expiring claimed or fresh pending jobs', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $device = CompanionDevice::factory()->for($user)->create();

    $stalePending = CompanionJob::factory()->for($device)->for($user)->expired()->create();
    $freshPending = app(CreateCompanionPingJobAction::class)($user, $device);
    $oldClaimed = CompanionJob::factory()->for($device)->for($user)->claimed()->expired()->create();

    $this->artisan(ExpireCompanionJobsCommand::class)
        ->assertSuccessful();

    expect($stalePending->fresh()->status)->toBe(CompanionJobStatus::Expired)
        ->and($freshPending->fresh()->status)->toBe(CompanionJobStatus::Pending)
        ->and($oldClaimed->fresh()->status)->toBe(CompanionJobStatus::Claimed);

    $scheduledCommands = collect(app(Schedule::class)->events())
        ->map(fn ($event): string => (string) $event->command)
        ->all();

    expect(collect($scheduledCommands)->contains(fn (string $command): bool => str_contains($command, 'companion:expire-jobs')))
        ->toBeTrue();
});

it('completes a claimed job and saves bounded results, rejecting non-claimed jobs and oversized payloads', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()->for($user)->withPlainTextToken($plainToken)->create();

    $pendingJob = app(CreateCompanionPingJobAction::class)($user, $device);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.complete', ['job' => $pendingJob->id]), [
            'result' => ['pong' => true],
        ])
        ->assertConflict();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.claim', ['job' => $pendingJob->id]))
        ->assertSuccessful();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.complete', ['job' => $pendingJob->id]), [
            'result' => ['blob' => str_repeat('x', CompanionJob::MAX_RESULT_BYTES + 100)],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('result');

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.complete', ['job' => $pendingJob->id]), [
            'result' => ['pong' => true, 'latency_ms' => 12],
        ])
        ->assertSuccessful()
        ->assertJsonPath('job.status', CompanionJobStatus::Completed->value);

    $completedJob = $pendingJob->fresh();
    expect($completedJob->status)->toBe(CompanionJobStatus::Completed)
        ->and($completedJob->result)->toBe(['pong' => true, 'latency_ms' => 12])
        ->and($completedJob->completed_at->equalTo(now()))->toBeTrue();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.complete', ['job' => $pendingJob->id]), [
            'result' => ['pong' => true],
        ])
        ->assertConflict();
});

it('fails a claimed job when the companion reports an unknown job type and rejects failing unclaimed jobs', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()->for($user)->withPlainTextToken($plainToken)->create();

    $job = app(CreateCompanionPingJobAction::class)($user, $device);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.fail', ['job' => $job->id]), [
            'reason' => 'Unsupported job type: unknown_op',
        ])
        ->assertConflict();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.claim', ['job' => $job->id]))
        ->assertSuccessful();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.jobs.fail', ['job' => $job->id]), [
            'reason' => 'Unsupported job type: unknown_op',
            'error_code' => 'unknown_job_type',
        ])
        ->assertSuccessful()
        ->assertJsonPath('job.status', CompanionJobStatus::Failed->value);

    $failedJob = $job->fresh();
    expect($failedJob->status)->toBe(CompanionJobStatus::Failed)
        ->and($failedJob->result)->toBe([
            'reason' => 'Unsupported job type: unknown_op',
            'error_code' => 'unknown_job_type',
        ])
        ->and($failedJob->completed_at->equalTo(now()))->toBeTrue();
});

it('lists pending unexpired jobs for the owning device in bounded queries without touching last_seen_at and enforces per-device rate limit', function () {
    $this->freezeSecond();

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $tokenA = CompanionDevice::generatePlainTextToken();
    $initialSeenAt = now()->subSeconds(10);
    $deviceA = CompanionDevice::factory()->for($userA)->withPlainTextToken($tokenA)->create([
        'last_seen_at' => $initialSeenAt,
    ]);
    $tokenB = CompanionDevice::generatePlainTextToken();
    $deviceB = CompanionDevice::factory()->for($userB)->withPlainTextToken($tokenB)->create();

    $pendingOne = app(CreateCompanionPingJobAction::class)($userA, $deviceA);
    $pendingTwo = app(CreateCompanionPingJobAction::class)($userA, $deviceA);
    CompanionJob::factory()->for($deviceA)->for($userA)->claimed()->create();
    CompanionJob::factory()->for($deviceA)->for($userA)->expired()->create();
    app(CreateCompanionPingJobAction::class)($userB, $deviceB);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $listResponse = $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->getJson(route('companion.jobs.index'))
        ->assertSuccessful()
        ->assertJsonPath('poll_interval', CompanionJob::POLL_INTERVAL_SECONDS);

    $listQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($listResponse->json('jobs'))->toHaveCount(2)
        ->and(array_column($listResponse->json('jobs'), 'id'))->toBe([$pendingOne->id, $pendingTwo->id])
        ->and($listResponse->json('jobs.0.created_at'))->toBe($pendingOne->created_at->toIso8601String())
        ->and($deviceA->fresh()->last_seen_at->equalTo($initialSeenAt))->toBeTrue()
        ->and(count($listQueries))->toBeLessThanOrEqual(3);

    // Query count on claim endpoint stays bounded and free of N+1 or context queries.
    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->postJson(route('companion.jobs.claim', ['job' => $pendingOne->id]))
        ->assertSuccessful();

    $claimQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($claimQueries))->toBeLessThanOrEqual(5);

    // Rate limit fits 3s polling (20/min) + claims with margin, scoped per device.
    expect(CompanionJob::MAX_POLL_ATTEMPTS_PER_MINUTE)->toBeGreaterThanOrEqual(40);

    for ($attempt = 1; $attempt <= CompanionJob::MAX_POLL_ATTEMPTS_PER_MINUTE - 2; $attempt++) {
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->getJson(route('companion.jobs.index'))
            ->assertSuccessful();
    }

    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->getJson(route('companion.jobs.index'))
        ->assertTooManyRequests();

    $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->getJson(route('companion.jobs.index'))
        ->assertSuccessful();
});
