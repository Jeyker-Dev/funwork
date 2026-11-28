<?php

use App\Actions\Auth\CreateApiTokenAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Models\CompanionDevice;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

it('authenticates GET /api/companion/me with a valid device token and returns device name and user display name', function () {
    $user = User::factory()->create([
        'name' => 'Jane Doe',
        'username' => 'janedoe',
    ]);

    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'name' => 'Jane Laptop',
            'platform' => 'darwin',
            'companion_version' => '0.1.0',
        ]);

    $response = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.me'))
        ->assertSuccessful()
        ->assertExactJson([
            'device' => [
                'id' => $device->id,
                'name' => 'Jane Laptop',
                'platform' => 'darwin',
                'version' => '0.1.0',
            ],
            'user' => [
                'display_name' => 'janedoe',
            ],
        ]);

    expect($response->headers->getCookies())->toBeEmpty();
});

it('rejects GET /api/companion/me without a Bearer token', function () {
    $this->getJson(route('companion.me'))
        ->assertUnauthorized();
});

it('rejects GET /api/companion/me when the device has been revoked', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();

    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    app(RevokeCompanionDeviceAction::class)($user, $device);

    expect($device->fresh()->isRevoked())->toBeTrue();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson(route('companion.me'))
        ->assertUnauthorized();
});

it('rejects GET /api/companion/me when the token has a wrong prefix even if its hash matches', function () {
    $user = User::factory()->create();
    $wrongPrefixToken = 'xx_'.str_repeat('a', 40);

    CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($wrongPrefixToken)
        ->create();

    $this->withHeader('Authorization', 'Bearer '.$wrongPrefixToken)
        ->getJson(route('companion.me'))
        ->assertUnauthorized();
});

it('rejects an MCP ApiToken on GET /api/companion/me', function () {
    $user = User::factory()->create();
    $createdApiToken = app(CreateApiTokenAction::class)($user, 'MCP Token');

    $this->withHeader('Authorization', 'Bearer '.$createdApiToken->plainTextToken)
        ->getJson(route('companion.me'))
        ->assertUnauthorized();
});

it('rejects a companion device token on the MCP endpoint and on authenticated web routes', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();

    CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ])
        ->assertUnauthorized();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->get(route('projects'))
        ->assertRedirect(route('login'));
});

it('allows only the owner to view or revoke a companion device', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();

    $device = CompanionDevice::factory()->for($owner)->create();

    expect(Gate::forUser($owner)->allows('view', $device))->toBeTrue()
        ->and(Gate::forUser($otherUser)->allows('view', $device))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('revoke', $device))->toBeTrue()
        ->and(Gate::forUser($otherUser)->allows('revoke', $device))->toBeFalse();

    expect(fn () => app(RevokeCompanionDeviceAction::class)($otherUser, $device))
        ->toThrow(AuthorizationException::class);

    expect($device->fresh()->isRevoked())->toBeFalse();

    app(RevokeCompanionDeviceAction::class)($owner, $device);

    expect($device->fresh()->isRevoked())->toBeTrue()
        ->and($owner->companionDevices()->pluck('id')->all())->toBe([$device->id])
        ->and($otherUser->companionDevices()->count())->toBe(0);
});
