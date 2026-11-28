<?php

use App\Actions\Companion\ApproveCompanionPairingAction;
use App\Actions\Companion\DenyCompanionPairingAction;
use App\Actions\Companion\PollCompanionPairingAction;
use App\Actions\Companion\StartCompanionPairingAction;
use App\Enums\CompanionPairingStatus;
use App\Exceptions\Companion\ExpiredCompanionPairingCodeException;
use App\Exceptions\Companion\InvalidCompanionPairingCodeException;
use App\Models\CompanionDevice;
use App\Models\CompanionPairing;
use App\Models\User;

it('starts a pairing with an 8-character unambiguous user code and stores only the hashed device code', function () {
    $this->freezeSecond();

    $response = $this->postJson(route('companion.pairings.store'), [
        'name' => 'Work MacBook Pro',
        'platform' => 'darwin',
        'version' => '0.1.0',
    ])->assertCreated();

    expect($response->headers->getCookies())->toBeEmpty();

    $userCode = $response->json('user_code');
    $deviceCode = $response->json('device_code');

    expect($userCode)
        ->toBeString()
        ->toHaveLength(CompanionPairing::CODE_LENGTH)
        ->and($deviceCode)->toBeString()->not->toBeEmpty()
        ->and($response->json('verification_url'))->toBe(route('companion.pair'))
        ->and($response->json('expires_in'))->toBe(CompanionPairing::TTL_MINUTES * 60)
        ->and($response->json('interval'))->toBe(CompanionPairing::POLL_INTERVAL_SECONDS);

    foreach (str_split($userCode) as $character) {
        expect(str_contains(CompanionPairing::CODE_ALPHABET, $character))->toBeTrue();
        expect(['0', 'O', '1', 'I', 'L'])->not->toContain($character);
    }

    $pairing = CompanionPairing::query()->first();

    expect($pairing)->not->toBeNull()
        ->and($pairing->user_code)->toBe($userCode)
        ->and($pairing->device_code_hash)->toBe(CompanionPairing::hashDeviceCode($deviceCode))
        ->and($pairing->device_code_hash)->not->toBe($deviceCode)
        ->and($pairing->toArray())->not->toHaveKey('device_code_hash')
        ->and($pairing->device_name)->toBe('Work MacBook Pro')
        ->and($pairing->platform)->toBe('darwin')
        ->and($pairing->companion_version)->toBe('0.1.0')
        ->and($pairing->status)->toBe(CompanionPairingStatus::Pending)
        ->and($pairing->user_id)->toBeNull()
        ->and($pairing->companion_device_id)->toBeNull()
        ->and($pairing->expires_at->equalTo(now()->addMinutes(CompanionPairing::TTL_MINUTES)))->toBeTrue();
});

it('validates name, platform, and version when starting a pairing and always returns JSON', function (array $payload, string $errorField) {
    $this->post('/api/companion/pairings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorField);
})->with([
    'missing name' => [['platform' => 'linux', 'version' => '0.1.0'], 'name'],
    'blank name' => [['name' => '   ', 'platform' => 'linux', 'version' => '0.1.0'], 'name'],
    'missing platform' => [['name' => 'My PC', 'version' => '0.1.0'], 'platform'],
    'missing version' => [['name' => 'My PC', 'platform' => 'linux'], 'version'],
]);

it('requires authentication for the pairing verification URL placeholder', function () {
    $this->get(route('companion.pair'))->assertRedirect(route('login'));

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('companion.pair'))
        ->assertSuccessful();
});

it('returns pending when polling an unapproved, unexpired pairing', function () {
    $start = $this->postJson(route('companion.pairings.store'), [
        'name' => 'Linux Workstation',
        'platform' => 'linux',
        'version' => '0.1.0',
    ])->assertCreated();

    $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $start->json('device_code'),
    ])
        ->assertSuccessful()
        ->assertExactJson(['status' => 'pending']);
});

it('returns denied when polling a denied pairing and never creates a device', function () {
    $user = User::factory()->create();
    $start = $this->postJson(route('companion.pairings.store'), [
        'name' => 'Unknown Laptop',
        'platform' => 'windows',
        'version' => '0.1.0',
    ])->assertCreated();

    app(DenyCompanionPairingAction::class)($user, $start->json('user_code'));

    $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $start->json('device_code'),
    ])
        ->assertSuccessful()
        ->assertExactJson(['status' => 'denied']);

    expect(CompanionDevice::query()->count())->toBe(0);
});

it('returns the identical expired response for unknown and expired device codes', function () {
    $this->freezeTime();

    $start = $this->postJson(route('companion.pairings.store'), [
        'name' => 'Old Laptop',
        'platform' => 'darwin',
        'version' => '0.1.0',
    ])->assertCreated();

    $this->travel(CompanionPairing::TTL_MINUTES + 1)->minutes();

    $expiredResponse = $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $start->json('device_code'),
    ])->assertSuccessful();

    $unknownResponse = $this->postJson(route('companion.pairings.poll'), [
        'device_code' => 'completely-unknown-device-code-secret',
    ])->assertSuccessful();

    expect($expiredResponse->status())->toBe($unknownResponse->status())
        ->and($expiredResponse->json())->toBe(['status' => 'expired'])
        ->and($unknownResponse->json())->toBe($expiredResponse->json());

    expect(CompanionPairing::query()->first()->status)->toBe(CompanionPairingStatus::Expired);
});

it('returns the plain device token once on approval, stores only its hash, and denies a second poll', function () {
    $user = User::factory()->create();
    $start = $this->postJson(route('companion.pairings.store'), [
        'name' => 'Studio Mac',
        'platform' => 'darwin',
        'version' => '0.2.0',
    ])->assertCreated();

    app(ApproveCompanionPairingAction::class)($user, $start->json('user_code'));

    $firstPoll = $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $start->json('device_code'),
    ])->assertSuccessful();

    $plainToken = $firstPoll->json('token');

    expect($firstPoll->json('status'))->toBe('approved')
        ->and($plainToken)->toBeString()->toStartWith(CompanionDevice::TOKEN_PREFIX)
        ->and($firstPoll->json('device.name'))->toBe('Studio Mac');

    $device = CompanionDevice::query()->first();
    $pairing = CompanionPairing::query()->first();

    expect($device)->not->toBeNull()
        ->and($device->user_id)->toBe($user->id)
        ->and($device->name)->toBe('Studio Mac')
        ->and($device->platform)->toBe('darwin')
        ->and($device->companion_version)->toBe('0.2.0')
        ->and($device->token_hash)->toBe(CompanionDevice::hashToken($plainToken))
        ->and($device->token_hash)->not->toBe($plainToken)
        ->and($device->toArray())->not->toHaveKey('token_hash')
        ->and($pairing->status)->toBe(CompanionPairingStatus::Consumed)
        ->and($pairing->companion_device_id)->toBe($device->id);

    $secondPoll = $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $start->json('device_code'),
    ])->assertSuccessful();

    expect($secondPoll->json())->toBe(['status' => 'expired'])
        ->and($secondPoll->json())->not->toHaveKey('token')
        ->and(CompanionDevice::query()->count())->toBe(1);
});

it('expires an approved pairing if polled after its expiration time without issuing a token', function () {
    $this->freezeTime();

    $user = User::factory()->create();
    $start = $this->postJson(route('companion.pairings.store'), [
        'name' => 'Delayed Mac',
        'platform' => 'darwin',
        'version' => '0.1.0',
    ])->assertCreated();

    app(ApproveCompanionPairingAction::class)($user, $start->json('user_code'));

    $this->travel(CompanionPairing::TTL_MINUTES + 1)->minutes();

    $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $start->json('device_code'),
    ])
        ->assertSuccessful()
        ->assertExactJson(['status' => 'expired']);

    expect(CompanionDevice::query()->count())->toBe(0);
});

it('normalizes lowercase and dashed codes when approving and binds the pairing to the approving user', function () {
    $user = User::factory()->create();
    $pairing = CompanionPairing::factory()->create([
        'user_code' => 'K7M3P9QX',
    ]);

    $approved = app(ApproveCompanionPairingAction::class)($user, '  k7m3-p9qx  ');

    expect($approved->id)->toBe($pairing->id)
        ->and($approved->status)->toBe(CompanionPairingStatus::Approved)
        ->and($approved->user_id)->toBe($user->id);
});

it('normalizes lowercase and dashed codes when denying and binds the pairing to the denying user', function () {
    $user = User::factory()->create();
    $pairing = CompanionPairing::factory()->create([
        'user_code' => 'R4T8W2ZN',
    ]);

    $denied = app(DenyCompanionPairingAction::class)($user, 'r4t8-w2zn');

    expect($denied->id)->toBe($pairing->id)
        ->and($denied->status)->toBe(CompanionPairingStatus::Denied)
        ->and($denied->user_id)->toBe($user->id);
});

it('rejects approving or denying an unknown, expired, or already handled pairing code', function () {
    $this->freezeTime();

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    expect(fn () => app(ApproveCompanionPairingAction::class)($userA, 'ZZZZ-ZZZZ'))
        ->toThrow(InvalidCompanionPairingCodeException::class);

    expect(fn () => app(DenyCompanionPairingAction::class)($userA, 'ZZZZ-ZZZZ'))
        ->toThrow(InvalidCompanionPairingCodeException::class);

    $expiredPairing = CompanionPairing::factory()->expired()->create();

    expect(fn () => app(ApproveCompanionPairingAction::class)($userA, $expiredPairing->user_code))
        ->toThrow(ExpiredCompanionPairingCodeException::class);

    expect($expiredPairing->fresh()->status)->toBe(CompanionPairingStatus::Expired);

    $expiredForDeny = CompanionPairing::factory()->expired()->create();

    expect(fn () => app(DenyCompanionPairingAction::class)($userA, $expiredForDeny->user_code))
        ->toThrow(ExpiredCompanionPairingCodeException::class);

    $pendingPairing = CompanionPairing::factory()->create();
    app(ApproveCompanionPairingAction::class)($userA, $pendingPairing->user_code);

    expect(fn () => app(ApproveCompanionPairingAction::class)($userB, $pendingPairing->user_code))
        ->toThrow(InvalidCompanionPairingCodeException::class);

    expect(fn () => app(DenyCompanionPairingAction::class)($userB, $pendingPairing->user_code))
        ->toThrow(InvalidCompanionPairingCodeException::class);

    expect($pendingPairing->fresh()->user_id)->toBe($userA->id)
        ->and($pendingPairing->fresh()->status)->toBe(CompanionPairingStatus::Approved);
});

it('rate limits pairing start requests per IP address', function () {
    for ($attempt = 1; $attempt <= StartCompanionPairingAction::MAX_ATTEMPTS_PER_MINUTE; $attempt++) {
        $this->postJson(route('companion.pairings.store'), [
            'name' => "Device {$attempt}",
            'platform' => 'linux',
            'version' => '0.1.0',
        ])->assertCreated();
    }

    $this->postJson(route('companion.pairings.store'), [
        'name' => 'Overflow Device',
        'platform' => 'linux',
        'version' => '0.1.0',
    ])->assertTooManyRequests();
});

it('rate limits pairing poll requests per device code without throttling another device code', function () {
    $firstCode = 'first-device-code-secret';
    $secondCode = 'second-device-code-secret';

    for ($attempt = 1; $attempt <= PollCompanionPairingAction::MAX_ATTEMPTS_PER_MINUTE; $attempt++) {
        $this->postJson(route('companion.pairings.poll'), [
            'device_code' => $firstCode,
        ])->assertSuccessful();
    }

    $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $firstCode,
    ])->assertTooManyRequests();

    $this->postJson(route('companion.pairings.poll'), [
        'device_code' => $secondCode,
    ])->assertSuccessful();
});
