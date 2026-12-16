<?php

use App\Enums\AgentAuthStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Enums\CompanionJobType;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\User;
use Livewire\Livewire;

it('replaces the coming soon row on Integrations with Your computers and shows empty state with pairing guide open', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('integrations.edit'))
        ->assertSuccessful()
        ->assertSeeLivewire('settings.companion-devices')
        ->assertSee('Your computers')
        ->assertSee('How to pair a computer')
        ->assertSee('https://github.com/Jeyker-Dev/keystone-companion/releases/latest/download/keystone-companion')
        ->assertSee('keystone-companion pair')
        ->assertDontSee('install.sh')
        ->assertDontSee('Coming soon')
        ->assertDontSee('KEY-8942-XN')
        ->assertDontSee('Socket established')
        ->assertDontSee('ephemeral TLS');

    Livewire::actingAs($user)
        ->test('settings.companion-devices')
        ->assertSet('guideOpen', true)
        ->assertSee('No computers paired yet')
        ->assertDontSeeHtml('wire:poll');
});

it('lists only the authenticated user non-revoked devices with online, offline, and agent chip states', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $onlineDevice = CompanionDevice::factory()->for($user)->create([
        'name' => 'jeyker-thinkpad',
        'platform' => 'linux',
        'companion_version' => '0.2.0',
        'last_seen_at' => now()->subSeconds(10),
        'agents' => [
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1'],
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.9'],
        ],
    ]);

    $offlineDevice = CompanionDevice::factory()->for($user)->create([
        'name' => 'work-macbook',
        'platform' => 'darwin',
        'companion_version' => '0.1.0',
        'last_seen_at' => now()->subMinutes(10),
        'agents' => [
            ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.0'],
        ],
    ]);

    CompanionDevice::factory()->for($user)->revoked()->create([
        'name' => 'revoked-laptop',
    ]);

    CompanionDevice::factory()->for($otherUser)->create([
        'name' => 'someone-else-pc',
        'last_seen_at' => now(),
    ]);

    $component = Livewire::actingAs($user)
        ->test('settings.companion-devices')
        ->assertSet('guideOpen', false)
        ->assertSee('jeyker-thinkpad')
        ->assertSee('work-macbook')
        ->assertDontSee('revoked-laptop')
        ->assertDontSee('someone-else-pc')
        ->assertSee('Online')
        ->assertSee('Offline')
        ->assertSee('Claude Code 2.1')
        ->assertSee('Codex 0.9')
        ->assertSee('Antigravity 1.0')
        ->assertDontSeeHtml('wire:poll');

    $html = $component->html();
    expect($html)->toContain('data-test="test-connection-'.$onlineDevice->id.'"')
        ->and($html)->toContain('data-test="test-connection-disabled-'.$offlineDevice->id.'"');
});

it('tests connection with a Ping job, polls only while pending or claimed, and renders completed, failed, and expired states', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $device = CompanionDevice::factory()->for($user)->create([
        'name' => 'dev-workstation',
        'last_seen_at' => now(),
    ]);

    $component = Livewire::actingAs($user)
        ->test('settings.companion-devices')
        ->assertDontSeeHtml('wire:poll')
        ->call('testConnection', $device->id)
        ->assertSee('Waiting for the computer')
        ->assertSeeHtml('wire:poll');

    $job = CompanionJob::query()->where('companion_device_id', $device->id)->first();
    expect($job)->not->toBeNull()
        ->and($job->type)->toBe(CompanionJobType::Ping)
        ->and($job->status)->toBe(CompanionJobStatus::Pending);

    // Still polls while claimed.
    $job->update([
        'status' => CompanionJobStatus::Claimed,
        'claimed_at' => now(),
    ]);

    $component->call('refreshPingJobs')
        ->assertSee('Waiting for the computer')
        ->assertSeeHtml('wire:poll');

    // Stops polling and shows round-trip duration when completed.
    $job->update([
        'status' => CompanionJobStatus::Completed,
        'result' => ['pong' => true],
        'completed_at' => $job->created_at->addSeconds(2),
    ]);

    $component->call('refreshPingJobs')
        ->assertSee('Ping round trip 2000 ms')
        ->assertDontSeeHtml('wire:poll');

    // Failed job shows failure reason and does not poll.
    $component->call('testConnection', $device->id)
        ->assertSeeHtml('wire:poll');

    $failedJob = CompanionJob::query()->latest('id')->first();
    $failedJob->update([
        'status' => CompanionJobStatus::Failed,
        'result' => ['reason' => 'Unsupported job type'],
        'completed_at' => now(),
    ]);

    $component->call('refreshPingJobs')
        ->assertSee('Unsupported job type')
        ->assertDontSeeHtml('wire:poll');

    // Expired job shows timeout message and stops polling.
    $component->call('testConnection', $device->id)
        ->assertSeeHtml('wire:poll');

    $this->travel(CompanionJob::PENDING_TTL_SECONDS + 5)->seconds();

    $component->call('refreshPingJobs')
        ->assertSee('The computer did not answer in time')
        ->assertDontSeeHtml('wire:poll');
});

it('revokes a device after confirmation and removes it from the list', function () {
    $user = User::factory()->create();
    $device = CompanionDevice::factory()->for($user)->create([
        'name' => 'old-macbook',
        'last_seen_at' => now(),
    ]);

    Livewire::actingAs($user)
        ->test('settings.companion-devices')
        ->assertSee('old-macbook')
        ->call('confirmRevoke', $device->id)
        ->assertSet('revokingDeviceId', $device->id)
        ->call('revokeDevice')
        ->assertSet('revokingDeviceId', null)
        ->assertDontSee('old-macbook');

    expect($device->fresh()->isRevoked())->toBeTrue();
});

it('forbids testing or revoking another user device even if the Livewire call is tampered with', function () {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();

    $ownerDevice = CompanionDevice::factory()->for($owner)->create([
        'name' => 'private-workstation',
        'last_seen_at' => now(),
    ]);

    Livewire::actingAs($attacker)
        ->test('settings.companion-devices')
        ->call('testConnection', $ownerDevice->id)
        ->assertForbidden();

    Livewire::actingAs($attacker)
        ->test('settings.companion-devices')
        ->call('confirmRevoke', $ownerDevice->id)
        ->assertForbidden();

    expect(CompanionJob::query()->count())->toBe(0)
        ->and($ownerDevice->fresh()->isRevoked())->toBeFalse();
});

it('never leaks plain tokens or token hashes in rendered HTML or Livewire snapshots', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $tokenHash = CompanionDevice::hashToken($plainToken);

    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'name' => 'safe-macbook',
            'last_seen_at' => now(),
        ]);

    $component = Livewire::actingAs($user)
        ->test('settings.companion-devices')
        ->call('testConnection', $device->id);

    $html = $component->html();
    $snapshotJson = json_encode($component->snapshot, JSON_THROW_ON_ERROR);

    expect($html)
        ->not->toContain($plainToken)
        ->not->toContain($tokenHash)
        ->and($snapshotJson)
        ->not->toContain($plainToken)
        ->not->toContain($tokenHash);
});

it('shows signed_in status and Not signed in reason next to agents in the device view', function () {
    $user = User::factory()->create();

    CompanionDevice::factory()->for($user)->create([
        'name' => 'workstation-1',
        'last_seen_at' => now(),
        'agents' => [
            ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_out'],
            ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'auth_status' => 'signed_in'],
            ['name' => CompanionAgentCli::OpenCode->value, 'version' => '1.19.6'],
        ],
    ]);

    Livewire::actingAs($user)
        ->test('settings.companion-devices')
        ->assertOk()
        ->assertSee('Codex 0.177.4')
        ->assertSee('Not signed in')
        ->assertSee(AgentAuthStatus::SignedOut->blockedReason('Codex'))
        ->assertSee('Claude Code 2.1.341')
        ->assertSee('Signed in')
        ->assertSee('OpenCode 1.19.6');
});
