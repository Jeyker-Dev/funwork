<?php

use App\Models\AiMessagePermission;
use App\Models\Project;
use App\Models\User;

it('flags an ask permission whose command names a default blocked path', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['title' => 'cat .env']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->blocked_path)->toBe('.env');
});

it('does not flag an ask permission whose command names no blocked path', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['title' => 'find . -name "*.php"']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->blocked_path)->toBeNull();
});

it('uses the project blocked paths instead of the defaults when the project overrides them', function () {
    $owner = User::factory()->create();
    [, $token, , $message, $project] = setupAskDevice($owner);
    $project->update(['blocked_paths' => ['secrets/']]);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['title' => 'cat .env']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->blocked_path)->toBeNull();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['title' => 'cat secrets/token.txt']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->where('title', 'cat secrets/token.txt')->sole()->blocked_path)->toBe('secrets/');
});

it('keeps the default blocked paths when a project has not overridden them', function () {
    expect(Project::factory()->make()->effectiveBlockedPaths())
        ->toContain('.env', 'database/migrations/');
});

it('flags a blocked path from the command text even when the tool title hides it', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['title' => 'Run command', 'command' => 'cat .env']),
        )
        ->assertCreated();

    expect(AiMessagePermission::query()->sole()->blocked_path)->toBe('.env');
});

it('rejects a command longer than the allowed length', function () {
    $owner = User::factory()->create();
    [, $token, , $message] = setupAskDevice($owner);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson(
            route('companion.asks.permissions.store', ['message' => $message->id]),
            askPermissionPayload(['command' => str_repeat('a', 2001)]),
        )
        ->assertJsonValidationErrors('command');
});
