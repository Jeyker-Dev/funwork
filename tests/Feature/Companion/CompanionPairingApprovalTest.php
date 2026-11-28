<?php

use App\Actions\Companion\ApproveCompanionPairingAction;
use App\Actions\Companion\DenyCompanionPairingAction;
use App\Actions\Companion\LookupCompanionPairingAction;
use App\Actions\Companion\PollCompanionPairingAction;
use App\Enums\CompanionPairingStatus;
use App\Models\CompanionPairing;
use App\Models\User;
use Livewire\Livewire;

it('requires authentication for the pairing approval page and renders the Livewire page for authenticated users', function () {
    $this->get(route('companion.pair'))
        ->assertRedirect(route('login'));

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('companion.pair'))
        ->assertSuccessful()
        ->assertSeeLivewire('pages::companion.pair')
        ->assertSee('Pair a computer')
        ->assertSee("Didn't start this? Click Deny. Codes expire after 10 minutes.")
        ->assertDontSee('Step 2 of 2')
        ->assertDontSee('CLI Quick command');
});

it('prefills from the code query parameter and looks up pending pairing without binding or approving it', function () {
    $user = User::factory()->create();
    $pairing = CompanionPairing::factory()->create([
        'user_code' => 'KQ7MX4PD',
        'device_name' => 'jeyker-thinkpad',
        'platform' => 'linux',
        'companion_version' => '0.1.0',
    ]);

    $this->actingAs($user)
        ->get(route('companion.pair', ['code' => 'kq7m-x4pd']))
        ->assertSuccessful()
        ->assertSee('This computer wants access to your account')
        ->assertSee('jeyker-thinkpad')
        ->assertSee('v0.1.0');

    expect($pairing->fresh()->status)->toBe(CompanionPairingStatus::Pending)
        ->and($pairing->fresh()->user_id)->toBeNull();
});

it('normalizes user code input, displays device details, and approves pairing for the current user', function () {
    $user = User::factory()->create();
    $pairing = CompanionPairing::factory()->create([
        'user_code' => 'R4T8W2ZN',
        'device_name' => 'studio-macbook',
        'platform' => 'darwin',
        'companion_version' => '0.2.0',
    ]);

    Livewire::actingAs($user)
        ->test('pages::companion.pair')
        ->set('code', '  r4t8-w2zn  ')
        ->call('lookup')
        ->assertHasNoErrors()
        ->assertSee('This computer wants access to your account')
        ->assertSee('studio-macbook')
        ->assertSee('v0.2.0')
        ->call('approve')
        ->assertSee('Computer paired. You can go back to your terminal.')
        ->assertSee('Go to Your computers');

    expect($pairing->fresh()->status)->toBe(CompanionPairingStatus::Approved)
        ->and($pairing->fresh()->user_id)->toBe($user->id);
});

it('denies a pairing request and shows the denied confirmation state', function () {
    $user = User::factory()->create();
    $pairing = CompanionPairing::factory()->create([
        'user_code' => 'M9P2K7QX',
        'device_name' => 'unknown-laptop',
        'platform' => 'windows',
        'companion_version' => '0.1.0',
    ]);

    Livewire::actingAs($user)
        ->test('pages::companion.pair')
        ->set('code', 'm9p2k7qx')
        ->call('lookup')
        ->assertSee('unknown-laptop')
        ->call('deny')
        ->assertSee('Request denied. The computer was not paired.');

    expect($pairing->fresh()->status)->toBe(CompanionPairingStatus::Denied)
        ->and($pairing->fresh()->user_id)->toBe($user->id);
});

it('shows the exact same generic error message for invalid, expired, approved, denied, and consumed codes', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $expiredPairing = CompanionPairing::factory()->expired()->create(['user_code' => 'EXPP2345']);

    $approvedPairing = CompanionPairing::factory()->create(['user_code' => 'APPR2345']);
    app(ApproveCompanionPairingAction::class)($otherUser, $approvedPairing->user_code);

    $deniedPairing = CompanionPairing::factory()->create(['user_code' => 'DENY2345']);
    app(DenyCompanionPairingAction::class)($otherUser, $deniedPairing->user_code);

    $plainDeviceCode = CompanionPairing::generateDeviceCode();
    $consumedPairing = CompanionPairing::factory()
        ->withPlainDeviceCode($plainDeviceCode)
        ->create(['user_code' => 'CONS2345']);
    app(ApproveCompanionPairingAction::class)($otherUser, $consumedPairing->user_code);
    app(PollCompanionPairingAction::class)($plainDeviceCode);

    $genericError = 'This code is invalid or has expired.';

    foreach (['ZZZZ-ZZZZ', 'EXPP-2345', 'APPR-2345', 'DENY-2345', 'CONS-2345'] as $candidateCode) {
        Livewire::actingAs($user)
            ->test('pages::companion.pair')
            ->set('code', $candidateCode)
            ->call('lookup')
            ->assertHasErrors(['code'])
            ->assertSee($genericError)
            ->assertDontSee('This computer wants access to your account');
    }
});

it('rate limits pairing code lookups per user without affecting other users', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $validPairing = CompanionPairing::factory()->create(['user_code' => 'VALID234']);

    $componentA = Livewire::actingAs($userA)->test('pages::companion.pair');

    for ($attempt = 1; $attempt <= LookupCompanionPairingAction::MAX_ATTEMPTS_PER_MINUTE; $attempt++) {
        $componentA->set('code', 'ZZZZ-ZZZZ')->call('lookup');
    }

    $componentA->set('code', $validPairing->user_code)
        ->call('lookup')
        ->assertHasErrors(['code'])
        ->assertSee('Too many pairing code attempts')
        ->assertDontSee('This computer wants access to your account');

    Livewire::actingAs($userB)
        ->test('pages::companion.pair')
        ->set('code', $validPairing->user_code)
        ->call('lookup')
        ->assertHasNoErrors()
        ->assertSee('This computer wants access to your account');
});

it('never leaks device_code or device_code_hash in rendered HTML or Livewire snapshot', function () {
    $user = User::factory()->create();
    $plainDeviceCode = CompanionPairing::generateDeviceCode();
    $deviceCodeHash = CompanionPairing::hashDeviceCode($plainDeviceCode);

    CompanionPairing::factory()
        ->withPlainDeviceCode($plainDeviceCode)
        ->create([
            'user_code' => 'SAFE7892',
            'device_name' => 'clean-laptop',
        ]);

    $component = Livewire::actingAs($user)
        ->test('pages::companion.pair')
        ->set('code', 'SAFE-7892')
        ->call('lookup');

    $html = $component->html();
    $snapshotJson = json_encode($component->snapshot, JSON_THROW_ON_ERROR);

    expect($html)
        ->not->toContain($plainDeviceCode)
        ->not->toContain($deviceCodeHash)
        ->and($snapshotJson)
        ->not->toContain($plainDeviceCode)
        ->not->toContain($deviceCodeHash);
});
