<?php

use App\Actions\Companion\CreateCompanionPingJobAction;
use App\Actions\Companion\RecordCompanionHeartbeatAction;
use App\Actions\Companion\RevokeCompanionDeviceAction;
use App\Data\Companion\CompanionHeartbeatData;
use App\Enums\AgentAuthStatus;
use App\Enums\CompanionAgentCli;
use App\Enums\CompanionJobStatus;
use App\Models\CompanionDevice;
use App\Models\CompanionJob;
use App\Models\User;

it('updates last_seen_at, companion_version, and agents on heartbeat and returns heartbeat interval', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create([
            'companion_version' => '0.1.0',
            'agents' => null,
            'last_seen_at' => null,
        ]);

    $agents = [
        ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '1.0.24'],
        ['name' => CompanionAgentCli::Codex->value, 'version' => '0.4.1'],
        ['name' => CompanionAgentCli::GeminiCli->value, 'version' => '0.9.0'],
        ['name' => CompanionAgentCli::Antigravity->value, 'version' => '2.0.0'],
    ];

    $response = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.2.0',
            'agents' => $agents,
        ])
        ->assertSuccessful()
        ->assertExactJson([
            'heartbeat_interval' => CompanionDevice::HEARTBEAT_INTERVAL_SECONDS,
            'jobs' => [],
        ]);

    expect($response->headers->getCookies())->toBeEmpty();

    $freshDevice = $device->fresh();

    expect($freshDevice->companion_version)->toBe('0.2.0')
        ->and($freshDevice->agents)->toBe($agents)
        ->and($freshDevice->last_seen_at->equalTo(now()))->toBeTrue();
});

it('rejects invalid heartbeat payloads including unknown agent CLI names and duplicate agents', function (array $payload, string $errorKey) {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorKey);
})->with([
    'missing version' => [['agents' => []], 'companion_version'],
    'invalid agent name format' => [[
        'companion_version' => '0.1.0',
        'agents' => [['name' => 'Claude Code', 'version' => '1.0.0']],
    ], 'agents.0.name'],
    'unknown agent capability' => [[
        'companion_version' => '0.1.0',
        'agents' => [['name' => 'claude-code', 'version' => '1.0.0', 'capabilities' => ['shell']]],
    ], 'agents.0.capabilities.0'],
    'missing agent version' => [[
        'companion_version' => '0.1.0',
        'agents' => [['name' => 'claude-code']],
    ], 'agents.0.version'],
    'duplicate agent name' => [[
        'companion_version' => '0.1.0',
        'agents' => [
            ['name' => 'codex', 'version' => '1.0.0'],
            ['name' => 'codex', 'version' => '1.1.0'],
        ],
    ], 'agents.1.name'],
    'too many agents' => [[
        'companion_version' => '0.1.0',
        'agents' => [
            ['name' => 'claude-code', 'version' => '1.0.0'],
            ['name' => 'codex', 'version' => '1.0.0'],
            ['name' => 'gemini-cli', 'version' => '1.0.0'],
            ['name' => 'antigravity', 'version' => '1.0.0'],
            ['name' => 'opencode', 'version' => '1.0.0'],
            ['name' => 'extra', 'version' => '1.0.0'],
        ],
    ], 'agents'],
    'version too long' => [[
        'companion_version' => str_repeat('1', 41),
        'agents' => [],
    ], 'companion_version'],
    'agent version too long' => [[
        'companion_version' => '0.1.0',
        'agents' => [['name' => 'claude-code', 'version' => str_repeat('1', 61)]],
    ], 'agents.0.version'],
]);

it('rejects heartbeat from a revoked device with 401', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    app(RevokeCompanionDeviceAction::class)($user, $device);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.1.0',
            'agents' => [],
        ])
        ->assertUnauthorized();
});

it('considers a device online at 44 seconds and offline at 46 seconds via isOnline and online scope', function () {
    $this->freezeSecond();

    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create(['last_seen_at' => null]);

    expect($device->isOnline())->toBeFalse()
        ->and(CompanionDevice::query()->online()->pluck('id')->all())->toBe([]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.1.0',
            'agents' => [],
        ])
        ->assertSuccessful();

    $this->travel(44)->seconds();

    expect($device->fresh()->isOnline())->toBeTrue()
        ->and(CompanionDevice::query()->online()->pluck('id')->all())->toBe([$device->id]);

    $this->travel(2)->seconds();

    expect($device->fresh()->isOnline())->toBeFalse()
        ->and(CompanionDevice::query()->online()->pluck('id')->all())->toBe([]);

    // Revoked devices are never considered online even right after a heartbeat.
    $device->recordHeartbeat('0.1.0', []);
    expect($device->fresh()->isOnline())->toBeTrue();

    app(RevokeCompanionDeviceAction::class)($user, $device);
    expect($device->fresh()->isOnline())->toBeFalse()
        ->and(CompanionDevice::query()->online()->pluck('id')->all())->toBe([]);
});

it('returns only this device pending unexpired jobs on heartbeat and expires stale ones', function () {
    $this->freezeSecond();

    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $tokenA = CompanionDevice::generatePlainTextToken();
    $deviceA = CompanionDevice::factory()->for($userA)->withPlainTextToken($tokenA)->create();
    $deviceB = CompanionDevice::factory()->for($userB)->create();

    $pendingJobA = app(CreateCompanionPingJobAction::class)($userA, $deviceA);
    $otherDeviceJob = app(CreateCompanionPingJobAction::class)($userB, $deviceB);

    $claimedJobA = CompanionJob::factory()->for($deviceA)->for($userA)->claimed()->create();
    $expiredPendingJobA = CompanionJob::factory()->for($deviceA)->for($userA)->expired()->create();

    $response = $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.1.0',
            'agents' => [],
        ])
        ->assertSuccessful();

    expect($response->json('jobs'))->toHaveCount(1)
        ->and($response->json('jobs.0.id'))->toBe($pendingJobA->id)
        ->and($response->json('jobs.0.type'))->toBe('ping')
        ->and($response->json('jobs.0.payload'))->toBe(['device_id' => $deviceA->id])
        ->and($expiredPendingJobA->fresh()->status)->toBe(CompanionJobStatus::Expired)
        ->and($claimedJobA->fresh()->status)->toBe(CompanionJobStatus::Claimed)
        ->and($otherDeviceJob->fresh()->status)->toBe(CompanionJobStatus::Pending);
});

it('rate limits heartbeat requests per device without throttling another device from the same IP', function () {
    $user = User::factory()->create();

    $tokenA = CompanionDevice::generatePlainTextToken();
    $tokenB = CompanionDevice::generatePlainTextToken();

    CompanionDevice::factory()->for($user)->withPlainTextToken($tokenA)->create();
    CompanionDevice::factory()->for($user)->withPlainTextToken($tokenB)->create();

    for ($attempt = 1; $attempt <= RecordCompanionHeartbeatAction::MAX_ATTEMPTS_PER_MINUTE; $attempt++) {
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->postJson(route('companion.heartbeat'), [
                'companion_version' => '0.1.0',
                'agents' => [],
            ])
            ->assertSuccessful();
    }

    $this->withHeader('Authorization', 'Bearer '.$tokenA)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.1.0',
            'agents' => [],
        ])
        ->assertTooManyRequests();

    $this->withHeader('Authorization', 'Bearer '.$tokenB)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.1.0',
            'agents' => [],
        ])
        ->assertSuccessful();
});

it('stores reported per-agent models and current_model_id and preserves them when omitted for backwards compatibility', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $initialModels = [
        ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
        ['id' => 'gemini-4-neon-high', 'name' => 'Gemini 4 Neon (High)'],
    ];

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.5.0',
            'agents' => [
                [
                    'name' => CompanionAgentCli::Antigravity->value,
                    'version' => '1.5.20',
                    'current_model_id' => 'gemini-4-neon-high',
                    'models' => $initialModels,
                ],
            ],
        ])
        ->assertSuccessful();

    $fresh = $device->fresh();

    expect($fresh->agents)->toBe([
        ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
    ])
        ->and($fresh->agentModels(CompanionAgentCli::Antigravity))->toBe($initialModels)
        ->and($fresh->defaultAgentModelId(CompanionAgentCli::Antigravity))->toBe('gemini-4-neon-high');

    // Back-compat: companion 0.4.0 omits models and current_model_id on regular heartbeats.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.4.0',
            'agents' => [
                ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
            ],
        ])
        ->assertSuccessful();

    $afterLegacy = $device->fresh();

    expect($afterLegacy->agentModels(CompanionAgentCli::Antigravity))->toBe($initialModels)
        ->and($afterLegacy->defaultAgentModelId(CompanionAgentCli::Antigravity))->toBe('gemini-4-neon-high');

    // Explicit empty models replaces stored list and clears stale current_model_id.
    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.5.0',
            'agents' => [
                [
                    'name' => CompanionAgentCli::Antigravity->value,
                    'version' => '1.5.20',
                    'current_model_id' => null,
                    'models' => [],
                ],
            ],
        ])
        ->assertSuccessful();

    $afterClear = $device->fresh();

    expect($afterClear->agentModels(CompanionAgentCli::Antigravity))->toBe([])
        ->and($afterClear->defaultAgentModelId(CompanionAgentCli::Antigravity))->toBeNull();
});

it('caps reported models per agent and drops malformed or unknown model entries without failing heartbeat', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $models = [
        'not-an-array',
        ['id' => '', 'name' => 'Empty Id'],
        ['id' => 'missing-name'],
        ['id' => str_repeat('x', CompanionHeartbeatData::MAX_MODEL_ID_LENGTH + 1), 'name' => 'Too Long Id'],
        ['id' => 'too-long-name', 'name' => str_repeat('n', CompanionHeartbeatData::MAX_MODEL_NAME_LENGTH + 1)],
        ['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'],
        ['id' => 'gemini-4-neon-low', 'name' => 'Duplicate Id Dropped'],
    ];

    for ($i = 1; $i <= CompanionHeartbeatData::MAX_MODELS_PER_AGENT + 10; $i++) {
        $models[] = ['id' => "model-{$i}", 'name' => "Model {$i}"];
    }

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.5.0',
            'agents' => [
                [
                    'name' => CompanionAgentCli::Antigravity->value,
                    'version' => '1.5.20',
                    'current_model_id' => 'unknown-model-id',
                    'models' => $models,
                ],
            ],
        ])
        ->assertSuccessful();

    $stored = $device->fresh()->agentModels(CompanionAgentCli::Antigravity);

    expect($stored)->toHaveCount(CompanionHeartbeatData::MAX_MODELS_PER_AGENT)
        ->and($stored[0])->toBe(['id' => 'gemini-4-neon-low', 'name' => 'Gemini 4 Neon (Low)'])
        ->and($stored[1])->toBe(['id' => 'model-1', 'name' => 'Model 1'])
        ->and($device->fresh()->defaultAgentModelId(CompanionAgentCli::Antigravity))->toBeNull();
});

it('stores agent CLIs unknown to the server together with their declared capabilities', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create(['agents' => null]);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.2.0',
            'agents' => [
                ['name' => 'opencode', 'version' => '1.2.0', 'capabilities' => ['ask', 'ask']],
                ['name' => 'codex', 'version' => '0.4.1'],
            ],
        ])
        ->assertSuccessful();

    expect($device->fresh()->agents)->toBe([
        ['name' => 'opencode', 'version' => '1.2.0', 'capabilities' => ['ask']],
        ['name' => 'codex', 'version' => '0.4.1'],
    ]);
});

it('stores reported claude-code efforts and current_effort_id per agent CLI', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $efforts = [
        ['id' => 'low', 'name' => 'Low'],
        ['id' => 'high', 'name' => 'High'],
    ];

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.6.1',
            'agents' => [
                [
                    'name' => CompanionAgentCli::ClaudeCode->value,
                    'version' => '2.1.341',
                    'current_effort_id' => 'high',
                    'efforts' => $efforts,
                ],
            ],
        ])
        ->assertSuccessful();

    $fresh = $device->fresh();

    expect($fresh->agentEfforts(CompanionAgentCli::ClaudeCode))->toBe($efforts)
        ->and($fresh->defaultAgentEffortId(CompanionAgentCli::ClaudeCode))->toBe('high')
        ->and($fresh->hasAgentEffort(CompanionAgentCli::ClaudeCode, 'max'))->toBeFalse();
});

it('accepts signed_in and signed_out auth_status on heartbeat and rejects unknown values', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.7.0',
            'agents' => [
                ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_in'],
                ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'auth_status' => 'signed_out'],
            ],
        ])
        ->assertSuccessful();

    $fresh = $device->fresh();

    expect($fresh->agents)->toBe([
        ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'signed_in'],
        ['name' => CompanionAgentCli::ClaudeCode->value, 'version' => '2.1.341', 'auth_status' => 'signed_out'],
    ])
        ->and($fresh->agentAuthStatus(CompanionAgentCli::Codex))->toBe(AgentAuthStatus::SignedIn)
        ->and($fresh->agentAuthStatus(CompanionAgentCli::ClaudeCode))->toBe(AgentAuthStatus::SignedOut)
        ->and($fresh->isAgentSignedOut(CompanionAgentCli::ClaudeCode))->toBeTrue()
        ->and($fresh->isAgentSignedOut(CompanionAgentCli::Codex))->toBeFalse();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.7.0',
            'agents' => [
                ['name' => CompanionAgentCli::Codex->value, 'version' => '0.177.4', 'auth_status' => 'expired'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('agents.0.auth_status');
});

it('keeps agents without auth_status in heartbeat as unknown status', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    $device = CompanionDevice::factory()
        ->for($user)
        ->withPlainTextToken($plainToken)
        ->create();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.7.0',
            'agents' => [
                ['name' => CompanionAgentCli::OpenCode->value, 'version' => '1.19.6'],
                ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20', 'auth_status' => null],
            ],
        ])
        ->assertSuccessful();

    $fresh = $device->fresh();

    expect($fresh->agents)->toBe([
        ['name' => CompanionAgentCli::OpenCode->value, 'version' => '1.19.6'],
        ['name' => CompanionAgentCli::Antigravity->value, 'version' => '1.5.20'],
    ])
        ->and($fresh->agentAuthStatus(CompanionAgentCli::OpenCode))->toBeNull()
        ->and($fresh->agentAuthStatus(CompanionAgentCli::Antigravity))->toBeNull()
        ->and($fresh->isAgentSignedOut(CompanionAgentCli::OpenCode))->toBeFalse()
        ->and($fresh->isAgentSignedOut(CompanionAgentCli::Antigravity))->toBeFalse();
});

it('accepts a heartbeat that reports every agent CLI Keystone knows', function () {
    $user = User::factory()->create();
    $plainToken = CompanionDevice::generatePlainTextToken();
    CompanionDevice::factory()->for($user)->withPlainTextToken($plainToken)->create();

    $agents = array_map(
        static fn (CompanionAgentCli $cli): array => ['name' => $cli->value, 'version' => '1.0.0'],
        CompanionAgentCli::cases(),
    );

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson(route('companion.heartbeat'), [
            'companion_version' => '0.2.0',
            'agents' => $agents,
        ])
        ->assertSuccessful();
});

it('keeps the agent limit equal to the number of agent CLIs Keystone knows', function () {
    expect(CompanionHeartbeatData::MAX_AGENTS_COUNT)->toBe(count(CompanionAgentCli::cases()));
});
