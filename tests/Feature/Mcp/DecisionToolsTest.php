<?php

use App\Actions\Auth\CreateApiTokenAction;
use App\Enums\DecisionStatus;
use App\Mcp\Servers\KeystoneServer;
use App\Mcp\Tools\GetDecisionTool;
use App\Mcp\Tools\ListDecisionsTool;
use App\Mcp\Tools\LogDecisionTool;
use App\Mcp\Tools\ProposeDecisionChangeTool;
use App\Mcp\Tools\UpdateDecisionTool;
use App\Models\Decision;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('KeystoneServer registers list_decisions, get_decision, log_decision, propose_decision_change, and update_decision', function () {
    $user = User::factory()->create();
    $created = app(CreateApiTokenAction::class)($user, 'ADR Client');

    $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ])
        ->assertSuccessful()
        ->assertJsonFragment(['name' => 'list_decisions'])
        ->assertJsonFragment(['name' => 'get_decision'])
        ->assertJsonFragment(['name' => 'log_decision'])
        ->assertJsonFragment(['name' => 'propose_decision_change'])
        ->assertJsonFragment(['name' => 'update_decision']);
});

test('log_decision creates decisions with sequential ADR numbers and returns decisionDetail', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $firstPayload = [
        'project_id' => $project->id,
        'title' => 'Use PostgreSQL for analytics',
        'context' => "## Context\n\nWe need JSONB queries.",
        'decision' => 'Adopt PostgreSQL 17.',
        'consequences' => 'Requires managing migrations.',
    ];

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, $firstPayload)
        ->assertOk()
        ->assertName('log_decision')
        ->assertSee([
            'ADR-001',
            'Use PostgreSQL for analytics',
            'Proposed',
            'We need JSONB queries.',
            'Adopt PostgreSQL 17.',
            'Requires managing migrations.',
        ]);

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, [
            'project_id' => $project->id,
            'title' => 'Use Redis for cache',
            'context' => 'Low-latency reads needed.',
            'decision' => 'Use Redis 7.',
            'consequences' => 'Extra container in compose.',
            'status' => 'Accepted',
            'decided_at' => '2026-11-10',
        ])
        ->assertOk()
        ->assertSee([
            'ADR-002',
            'Use Redis for cache',
            'Accepted',
            '2026-11-10',
        ]);

    $decisions = Decision::where('project_id', $project->id)->orderBy('number')->get();

    expect($decisions)->toHaveCount(2)
        ->and($decisions[0]->number)->toBe(1)
        ->and($decisions[0]->code)->toBe('ADR-001')
        ->and($decisions[0]->created_by)->toBe($user->id)
        ->and($decisions[1]->number)->toBe(2)
        ->and($decisions[1]->code)->toBe('ADR-002');
});

test('log_decision defaults status to Proposed with null decided_at and sets today for Accepted or Rejected', function () {
    $this->freezeTime();

    $user = User::factory()->create(['timezone' => 'UTC']);
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $today = now('UTC')->toDateString();

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, [
            'project_id' => $project->id,
            'title' => 'Proposed default decision',
            'context' => 'Context',
            'decision' => 'Decision',
            'consequences' => 'Consequences',
        ])
        ->assertOk()
        ->assertSee('Proposed');

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, [
            'project_id' => $project->id,
            'title' => 'Accepted decision without date',
            'context' => 'Context',
            'decision' => 'Decision',
            'consequences' => 'Consequences',
            'status' => 'Accepted',
        ])
        ->assertOk()
        ->assertSee('Accepted')
        ->assertSee($today);

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, [
            'project_id' => $project->id,
            'title' => 'Rejected decision without date',
            'context' => 'Context',
            'decision' => 'Decision',
            'consequences' => 'Consequences',
            'status' => 'Rejected',
        ])
        ->assertOk()
        ->assertSee('Rejected')
        ->assertSee($today);

    $proposed = Decision::where('title', 'Proposed default decision')->firstOrFail();
    $accepted = Decision::where('title', 'Accepted decision without date')->firstOrFail();
    $rejected = Decision::where('title', 'Rejected decision without date')->firstOrFail();

    expect($proposed->status)->toBe(DecisionStatus::Proposed)
        ->and($proposed->decided_at)->toBeNull()
        ->and($accepted->status)->toBe(DecisionStatus::Accepted)
        ->and($accepted->decided_at?->format('Y-m-d'))->toBe($today)
        ->and($rejected->status)->toBe(DecisionStatus::Rejected)
        ->and($rejected->decided_at?->format('Y-m-d'))->toBe($today);
});

test('log_decision rejects Superseded and invalid statuses', function (string $status) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, [
            'project_id' => $project->id,
            'title' => 'Invalid status ADR',
            'context' => 'Context',
            'decision' => 'Decision',
            'consequences' => 'Consequences',
            'status' => $status,
        ])
        ->assertHasErrors();

    expect(Decision::where('project_id', $project->id)->exists())->toBeFalse();
})->with([
    'superseded' => DecisionStatus::Superseded->value,
    'invalid' => 'Approved',
]);

test('log_decision rejects missing required fields', function (string $missingField) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $payload = [
        'project_id' => $project->id,
        'title' => 'Valid title',
        'context' => 'Valid context',
        'decision' => 'Valid decision',
        'consequences' => 'Valid consequences',
    ];

    unset($payload[$missingField]);

    KeystoneServer::actingAs($user)
        ->tool(LogDecisionTool::class, $payload)
        ->assertHasErrors();

    expect(Decision::count())->toBe(0);
})->with([
    'project_id' => 'project_id',
    'title' => 'title',
    'context' => 'context',
    'decision' => 'decision',
    'consequences' => 'consequences',
]);

test('log_decision rejects creating a decision in another user project', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);

    KeystoneServer::actingAs($intruder)
        ->tool(LogDecisionTool::class, [
            'project_id' => $project->id,
            'title' => 'Unauthorized ADR',
            'context' => 'Context',
            'decision' => 'Decision',
            'consequences' => 'Consequences',
        ])
        ->assertHasErrors(['You are not authorized to create decisions in this project.']);

    expect(Decision::where('project_id', $project->id)->exists())->toBeFalse();
});

test('log_decision rejects unauthenticated requests', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    KeystoneServer::tool(LogDecisionTool::class, [
        'project_id' => $project->id,
        'title' => 'Unauthenticated ADR',
        'context' => 'Context',
        'decision' => 'Decision',
        'consequences' => 'Consequences',
    ])
        ->assertHasErrors(['Unauthenticated.']);

    expect(Decision::where('project_id', $project->id)->exists())->toBeFalse();
});

test('list_decisions returns only the project decisions ordered by number and filters by status', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $otherProject = Project::factory()->create(['owner_id' => $user->id]);

    Decision::factory()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 2,
        'title' => 'Second ADR',
        'status' => DecisionStatus::Accepted,
        'decided_at' => '2026-11-12',
    ]);

    Decision::factory()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'First ADR',
        'status' => DecisionStatus::Proposed,
        'decided_at' => null,
    ]);

    Decision::factory()->create([
        'project_id' => $otherProject->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Other Project ADR',
        'status' => DecisionStatus::Accepted,
    ]);

    $created = app(CreateApiTokenAction::class)($user, 'ADR Reader');

    $allResponse = $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list_decisions',
                'arguments' => [
                    'project_id' => $project->id,
                ],
            ],
        ])
        ->assertSuccessful();

    $payloadText = $allResponse->json('result.content.0.text');
    $decoded = json_decode((string) $payloadText, true, 512, JSON_THROW_ON_ERROR);

    expect(array_column($decoded['decisions'], 'code'))->toBe(['ADR-001', 'ADR-002'])
        ->and(array_column($decoded['decisions'], 'title'))->toBe(['First ADR', 'Second ADR'])
        ->and($decoded['decisions'][0]['status'])->toBe('Proposed')
        ->and($decoded['decisions'][0]['decided_at'])->toBeNull()
        ->and($decoded['decisions'][1]['status'])->toBe('Accepted')
        ->and($decoded['decisions'][1]['decided_at'])->toBe('2026-11-12')
        ->and($payloadText)->not->toContain('Other Project ADR');

    KeystoneServer::actingAs($user)
        ->tool(ListDecisionsTool::class, [
            'project_id' => $project->id,
            'status' => DecisionStatus::Accepted->value,
        ])
        ->assertOk()
        ->assertName('list_decisions')
        ->assertSee(['ADR-002', 'Second ADR'])
        ->assertDontSee(['ADR-001', 'First ADR', 'Other Project ADR']);
});

test('list_decisions rejects accessing another user project', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);

    KeystoneServer::actingAs($intruder)
        ->tool(ListDecisionsTool::class, [
            'project_id' => $project->id,
        ])
        ->assertHasErrors(['You are not authorized to access this project.']);
});

test('list_decisions rejects unauthenticated requests', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);

    KeystoneServer::tool(ListDecisionsTool::class, [
        'project_id' => $project->id,
    ])
        ->assertHasErrors(['Unauthenticated.']);
});

test('get_decision returns the full ADR details including replacement for the project owner', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $replacement = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 2,
        'title' => 'Use Ask and Runs inside Keystone',
        'decided_at' => '2026-12-20',
    ]);

    $decision = Decision::factory()->superseded($replacement)->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Use NotebookLM workflow',
        'context' => "## Context\n\nManual copy-paste workflow.",
        'decision' => 'Track work externally.',
        'consequences' => 'Extra context switching.',
        'decided_at' => '2026-10-31',
    ]);

    $created = app(CreateApiTokenAction::class)($user, 'ADR Detail Reader');

    $response = $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'get_decision',
                'arguments' => [
                    'decision_id' => $decision->id,
                ],
            ],
        ])
        ->assertSuccessful();

    $decoded = json_decode((string) $response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['id'])->toBe($decision->id)
        ->and($decoded['project_id'])->toBe($project->id)
        ->and($decoded['code'])->toBe('ADR-001')
        ->and($decoded['title'])->toBe('Use NotebookLM workflow')
        ->and($decoded['status'])->toBe('Superseded')
        ->and($decoded['context'])->toBe("## Context\n\nManual copy-paste workflow.")
        ->and($decoded['decision'])->toBe('Track work externally.')
        ->and($decoded['consequences'])->toBe('Extra context switching.')
        ->and($decoded['decided_at'])->toBe('2026-10-31')
        ->and($decoded['superseded_by_id'])->toBe($replacement->id)
        ->and($decoded['superseded_by'])->toBe([
            'id' => $replacement->id,
            'project_id' => $project->id,
            'code' => 'ADR-002',
            'title' => 'Use Ask and Runs inside Keystone',
            'status' => 'Accepted',
            'decided_at' => '2026-12-20',
        ]);
});

test('get_decision returns null replacement when the ADR is not superseded', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Proposed ADR',
        'context' => 'Some context',
        'decision' => 'Some decision',
        'consequences' => 'Some consequences',
    ]);

    $created = app(CreateApiTokenAction::class)($user, 'ADR Reader');

    $response = $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'get_decision',
                'arguments' => [
                    'decision_id' => $decision->id,
                ],
            ],
        ])
        ->assertSuccessful();

    $decoded = json_decode((string) $response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['superseded_by_id'])->toBeNull()
        ->and($decoded['superseded_by'])->toBeNull()
        ->and($decoded['decided_at'])->toBeNull();
});

test('get_decision returns Decision not found for an unknown decision id', function () {
    $user = User::factory()->create();

    KeystoneServer::actingAs($user)
        ->tool(GetDecisionTool::class, [
            'decision_id' => 999999,
        ])
        ->assertHasErrors(['Decision not found.']);
});

test('get_decision rejects accessing another user decision', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $decision = Decision::factory()->create([
        'project_id' => $project->id,
        'created_by' => $owner->id,
    ]);

    KeystoneServer::actingAs($intruder)
        ->tool(GetDecisionTool::class, [
            'decision_id' => $decision->id,
        ])
        ->assertHasErrors(['You are not authorized to view this decision.']);
});

test('get_decision rejects unauthenticated requests', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $decision = Decision::factory()->create([
        'project_id' => $project->id,
        'created_by' => $owner->id,
    ]);

    KeystoneServer::tool(GetDecisionTool::class, [
        'decision_id' => $decision->id,
    ])
        ->assertHasErrors(['Unauthenticated.']);
});

test('propose_decision_change returns the proposed diff without writing to the database', function () {
    $this->freezeTime();

    $user = User::factory()->create(['timezone' => 'UTC']);
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Original title',
        'context' => 'Original context',
        'decision' => 'Original decision',
        'consequences' => 'Original consequences',
    ]);

    $replacement = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 2,
        'title' => 'Replacement ADR',
        'decided_at' => '2026-12-20',
    ]);

    $created = app(CreateApiTokenAction::class)($user, 'ADR Proposer');
    $today = now('UTC')->toDateString();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'propose_decision_change',
                'arguments' => [
                    'decision_id' => $decision->id,
                    'title' => 'Updated title',
                    'status' => DecisionStatus::Superseded->value,
                    'superseded_by_id' => $replacement->id,
                ],
            ],
        ])
        ->assertSuccessful();

    $queries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains(strtolower($query), 'decisions')
            && preg_match('/^\s*(insert|update|delete)\b/i', $query) === 1);
    DB::disableQueryLog();

    expect($queries)->toBeEmpty();

    $decoded = json_decode((string) $response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['applied'])->toBeFalse()
        ->and($decoded['requires_confirmation'])->toBeTrue()
        ->and($decoded['changes']['title'])->toBe(['from' => 'Original title', 'to' => 'Updated title'])
        ->and($decoded['changes']['status'])->toBe(['from' => 'Proposed', 'to' => 'Superseded'])
        ->and($decoded['changes']['decided_at'])->toBe(['from' => null, 'to' => $today])
        ->and($decoded['changes']['superseded_by_id'])->toBe(['from' => null, 'to' => $replacement->id])
        ->and($decoded['proposed']['superseded_by']['code'])->toBe('ADR-002')
        ->and($decoded['current']['status'])->toBe('Proposed')
        ->and($decoded['current']['title'])->toBe('Original title');

    $fresh = $decision->fresh();

    expect($fresh->title)->toBe('Original title')
        ->and($fresh->status)->toBe(DecisionStatus::Proposed)
        ->and($fresh->decided_at)->toBeNull()
        ->and($fresh->superseded_by_id)->toBeNull();
});

test('propose_decision_change previews text-only edits without changing status or writing to the database', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $decision = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Use MySQL',
        'context' => 'Old context',
        'decision' => 'Old decision',
        'consequences' => 'Old consequences',
        'decided_at' => '2026-11-16',
    ]);

    $created = app(CreateApiTokenAction::class)($user, 'ADR Text Proposer');

    $response = $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'propose_decision_change',
                'arguments' => [
                    'decision_id' => $decision->id,
                    'context' => 'Updated context',
                    'consequences' => 'Updated consequences',
                ],
            ],
        ])
        ->assertSuccessful();

    $payload = json_decode((string) $response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['applied'])->toBeFalse()
        ->and($payload['changes'])->toBe([
            'context' => ['from' => 'Old context', 'to' => 'Updated context'],
            'consequences' => ['from' => 'Old consequences', 'to' => 'Updated consequences'],
        ])
        ->and($payload['proposed']['status'])->toBe('Accepted')
        ->and($payload['proposed']['decided_at'])->toBe('2026-11-16');

    expect($decision->fresh()->context)->toBe('Old context')
        ->and($decision->fresh()->consequences)->toBe('Old consequences');
});

test('propose_decision_change returns Decision not found for an unknown decision id', function () {
    $user = User::factory()->create();

    KeystoneServer::actingAs($user)
        ->tool(ProposeDecisionChangeTool::class, [
            'decision_id' => 999999,
            'title' => 'Missing ADR',
        ])
        ->assertHasErrors(['Decision not found.']);
});

test('propose_decision_change validates superseding rules without writing', function (string $scenario, string $expectedError) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $otherProject = Project::factory()->create(['owner_id' => $user->id]);

    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
    ]);
    $foreignDecision = Decision::factory()->accepted()->create([
        'project_id' => $otherProject->id,
        'created_by' => $user->id,
        'number' => 1,
    ]);

    $supersededById = match ($scenario) {
        'missing' => null,
        'self' => $decision->id,
        'nonexistent' => 999999,
        'foreign' => $foreignDecision->id,
    };

    $arguments = [
        'decision_id' => $decision->id,
        'status' => DecisionStatus::Superseded->value,
    ];

    if ($supersededById !== null) {
        $arguments['superseded_by_id'] = $supersededById;
    }

    KeystoneServer::actingAs($user)
        ->tool(ProposeDecisionChangeTool::class, $arguments)
        ->assertHasErrors([$expectedError]);

    expect($decision->fresh()->status)->toBe(DecisionStatus::Proposed)
        ->and($decision->fresh()->superseded_by_id)->toBeNull();
})->with([
    'missing replacement' => ['missing', 'A superseding decision is required when status is Superseded.'],
    'self replacement' => ['self', 'A decision cannot supersede itself.'],
    'nonexistent replacement' => ['nonexistent', 'The superseding decision must belong to the same project.'],
    'other project replacement' => ['foreign', 'The superseding decision must belong to the same project.'],
]);

test('propose_decision_change rejects another user decision', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $owner->id,
        'title' => 'Protected ADR',
    ]);

    KeystoneServer::actingAs($intruder)
        ->tool(ProposeDecisionChangeTool::class, [
            'decision_id' => $decision->id,
            'status' => DecisionStatus::Accepted->value,
        ])
        ->assertHasErrors(['You are not authorized to update this decision.']);

    expect($decision->fresh()->status)->toBe(DecisionStatus::Proposed);
});

test('propose_decision_change rejects unauthenticated requests', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $owner->id,
        'title' => 'Protected ADR',
    ]);

    KeystoneServer::tool(ProposeDecisionChangeTool::class, [
        'decision_id' => $decision->id,
        'status' => DecisionStatus::Accepted->value,
    ])
        ->assertHasErrors(['Unauthenticated.']);

    expect($decision->fresh()->status)->toBe(DecisionStatus::Proposed);
});

test('update_decision refuses to write when confirmed is missing or false', function (array $extraArguments) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Original title',
        'context' => 'Original context',
    ]);

    KeystoneServer::actingAs($user)
        ->tool(UpdateDecisionTool::class, [
            'decision_id' => $decision->id,
            'title' => 'Should not apply',
            'status' => DecisionStatus::Accepted->value,
            ...$extraArguments,
        ])
        ->assertHasErrors(['Decision update requires confirmed: true after explicit user confirmation in chat.']);

    $fresh = $decision->fresh();

    expect($fresh->title)->toBe('Original title')
        ->and($fresh->status)->toBe(DecisionStatus::Proposed)
        ->and($fresh->decided_at)->toBeNull();
})->with([
    'without confirmed' => [[]],
    'confirmed false' => [['confirmed' => false]],
]);

test('update_decision updates content, status, and replacement when confirmed is true', function () {
    $this->freezeTime();

    $user = User::factory()->create(['timezone' => 'UTC']);
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Legacy workflow',
        'context' => 'Old context',
        'decision' => 'Old decision',
        'consequences' => 'Old consequences',
    ]);

    $replacement = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 2,
        'title' => 'New workflow',
        'decided_at' => '2026-12-20',
    ]);

    $created = app(CreateApiTokenAction::class)($user, 'ADR Updater');
    $today = now('UTC')->toDateString();

    $response = $this->withHeader('Authorization', 'Bearer '.$created->plainTextToken)
        ->postJson(route('mcp.keystone'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'update_decision',
                'arguments' => [
                    'decision_id' => $decision->id,
                    'title' => 'Legacy workflow (superseded)',
                    'status' => DecisionStatus::Superseded->value,
                    'superseded_by_id' => $replacement->id,
                    'confirmed' => true,
                ],
            ],
        ])
        ->assertSuccessful();

    $decoded = json_decode((string) $response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['title'])->toBe('Legacy workflow (superseded)')
        ->and($decoded['status'])->toBe('Superseded')
        ->and($decoded['decided_at'])->toBe($today)
        ->and($decoded['superseded_by_id'])->toBe($replacement->id)
        ->and($decoded['superseded_by']['code'])->toBe('ADR-002')
        ->and($decoded['context'])->toBe('Old context');

    $fresh = $decision->fresh();

    expect($fresh->title)->toBe('Legacy workflow (superseded)')
        ->and($fresh->status)->toBe(DecisionStatus::Superseded)
        ->and($fresh->superseded_by_id)->toBe($replacement->id)
        ->and($fresh->decided_at?->format('Y-m-d'))->toBe($today);
});

test('update_decision clears superseded_by_id when confirmed transition leaves Superseded', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);

    $replacement = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 2,
    ]);

    $decision = Decision::factory()->superseded($replacement)->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'decided_at' => '2026-11-16',
    ]);

    KeystoneServer::actingAs($user)
        ->tool(UpdateDecisionTool::class, [
            'decision_id' => $decision->id,
            'status' => DecisionStatus::Accepted->value,
            'confirmed' => true,
        ])
        ->assertOk()
        ->assertSee('Accepted')
        ->assertDontSee('Superseded');

    expect($decision->fresh()->status)->toBe(DecisionStatus::Accepted)
        ->and($decision->fresh()->superseded_by_id)->toBeNull()
        ->and($decision->fresh()->decided_at?->format('Y-m-d'))->toBe('2026-11-16');
});

test('update_decision fails with domain validation errors for invalid superseding decisions', function (string $scenario, string $expectedError) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $otherProject = Project::factory()->create(['owner_id' => $user->id]);

    $decision = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'decided_at' => '2026-11-16',
    ]);
    $foreignDecision = Decision::factory()->accepted()->create([
        'project_id' => $otherProject->id,
        'created_by' => $user->id,
        'number' => 1,
    ]);

    $supersededById = match ($scenario) {
        'missing' => null,
        'self' => $decision->id,
        'nonexistent' => 999999,
        'foreign' => $foreignDecision->id,
    };

    $arguments = [
        'decision_id' => $decision->id,
        'status' => DecisionStatus::Superseded->value,
        'confirmed' => true,
    ];

    if ($supersededById !== null) {
        $arguments['superseded_by_id'] = $supersededById;
    }

    KeystoneServer::actingAs($user)
        ->tool(UpdateDecisionTool::class, $arguments)
        ->assertHasErrors([$expectedError]);

    expect($decision->fresh()->status)->toBe(DecisionStatus::Accepted)
        ->and($decision->fresh()->superseded_by_id)->toBeNull();
})->with([
    'missing replacement' => ['missing', 'A superseding decision is required when status is Superseded.'],
    'self replacement' => ['self', 'A decision cannot supersede itself.'],
    'nonexistent replacement' => ['nonexistent', 'The superseding decision must belong to the same project.'],
    'other project replacement' => ['foreign', 'The superseding decision must belong to the same project.'],
]);

test('update_decision rejects updating another user decision even with confirmed true', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $owner->id,
        'title' => 'Protected ADR',
    ]);

    KeystoneServer::actingAs($intruder)
        ->tool(UpdateDecisionTool::class, [
            'decision_id' => $decision->id,
            'title' => 'Hacked ADR',
            'confirmed' => true,
        ])
        ->assertHasErrors(['You are not authorized to update this decision.']);

    expect($decision->fresh()->title)->toBe('Protected ADR');
});

test('update_decision rejects unauthenticated requests', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $owner->id]);
    $decision = Decision::factory()->proposed()->create([
        'project_id' => $project->id,
        'created_by' => $owner->id,
        'title' => 'Protected ADR',
    ]);

    KeystoneServer::tool(UpdateDecisionTool::class, [
        'decision_id' => $decision->id,
        'title' => 'Hacked ADR',
        'confirmed' => true,
    ])
        ->assertHasErrors(['Unauthenticated.']);

    expect($decision->fresh()->title)->toBe('Protected ADR');
});

test('update_decision returns Decision not found for an unknown decision id', function () {
    $user = User::factory()->create();

    KeystoneServer::actingAs($user)
        ->tool(UpdateDecisionTool::class, [
            'decision_id' => 999999,
            'title' => 'Missing ADR',
            'confirmed' => true,
        ])
        ->assertHasErrors(['Decision not found.']);
});

test('update_decision preserves existing fields on confirmed partial text update', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['owner_id' => $user->id]);
    $decision = Decision::factory()->accepted()->create([
        'project_id' => $project->id,
        'created_by' => $user->id,
        'number' => 1,
        'title' => 'Keep title',
        'context' => 'Old context',
        'decision' => 'Keep decision',
        'consequences' => 'Keep consequences',
        'decided_at' => '2026-11-16',
    ]);

    KeystoneServer::actingAs($user)
        ->tool(UpdateDecisionTool::class, [
            'decision_id' => $decision->id,
            'context' => 'Clarified context',
            'confirmed' => true,
        ])
        ->assertOk()
        ->assertSee(['Keep title', 'Clarified context', 'Keep decision', '2026-11-16']);

    $fresh = $decision->fresh();

    expect($fresh->title)->toBe('Keep title')
        ->and($fresh->context)->toBe('Clarified context')
        ->and($fresh->decision)->toBe('Keep decision')
        ->and($fresh->status)->toBe(DecisionStatus::Accepted)
        ->and($fresh->decided_at?->format('Y-m-d'))->toBe('2026-11-16');
});
