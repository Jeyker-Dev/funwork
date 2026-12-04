<?php

it('defines the expected env keys and defaults in config/broadcasting.php and config/reverb.php', function () {
    $broadcastingConfigSource = file_get_contents(config_path('broadcasting.php'));
    $reverbConfigSource = file_get_contents(config_path('reverb.php'));

    expect($broadcastingConfigSource)
        ->toContain("env('BROADCAST_CONNECTION', 'null')")
        ->toContain("env('REVERB_APP_KEY')")
        ->toContain("env('REVERB_APP_SECRET')")
        ->toContain("env('REVERB_APP_ID')")
        ->toContain("env('REVERB_HOST')")
        ->toContain("env('REVERB_PORT', 443)")
        ->toContain("env('REVERB_SCHEME', 'https')")
        ->toContain("env('REVERB_SCHEME', 'https') === 'https'");

    expect($reverbConfigSource)
        ->toContain("env('REVERB_SERVER', 'reverb')")
        ->toContain("env('REVERB_SERVER_HOST', '0.0.0.0')")
        ->toContain("env('REVERB_SERVER_PORT', 8080)");
});

it('exposes the reverb broadcasting and server config keys via config overrides', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'override-key',
        'broadcasting.connections.reverb.secret' => 'override-secret',
        'broadcasting.connections.reverb.app_id' => 'override-app-id',
        'broadcasting.connections.reverb.options.host' => 'ws.example.test',
        'broadcasting.connections.reverb.options.port' => 443,
        'broadcasting.connections.reverb.options.scheme' => 'https',
        'broadcasting.connections.reverb.options.useTLS' => true,
        'reverb.servers.reverb.host' => '127.0.0.1',
        'reverb.servers.reverb.port' => 8080,
    ]);

    expect(config('broadcasting.default'))->toBe('reverb')
        ->and(config('broadcasting.connections.reverb.driver'))->toBe('reverb')
        ->and(config('broadcasting.connections.reverb.key'))->toBe('override-key')
        ->and(config('broadcasting.connections.reverb.secret'))->toBe('override-secret')
        ->and(config('broadcasting.connections.reverb.app_id'))->toBe('override-app-id')
        ->and(config('broadcasting.connections.reverb.options'))->toBe([
            'host' => 'ws.example.test',
            'port' => 443,
            'scheme' => 'https',
            'useTLS' => true,
        ])
        ->and(config('reverb.servers.reverb.host'))->toBe('127.0.0.1')
        ->and(config('reverb.servers.reverb.port'))->toBe(8080);
});
