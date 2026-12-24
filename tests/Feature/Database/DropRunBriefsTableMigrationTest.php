<?php

use App\Models\AgentRun;
use Illuminate\Support\Facades\Schema;

it('drops run_briefs while keeping agent_runs.brief snapshots readable and supports rollback', function () {
    $snapshot = [
        'ai_conversation_id' => 9,
        'content' => 'Legacy brief snapshot kept on the run.',
        'sources' => [101],
    ];

    $run = AgentRun::factory()->create(['brief' => $snapshot]);

    expect(Schema::hasTable('run_briefs'))->toBeFalse()
        ->and(Schema::hasColumn('agent_runs', 'brief'))->toBeTrue()
        ->and($run->fresh()->brief)->toBe($snapshot);

    $migration = require database_path('migrations/2026_12_24_192800_drop_run_briefs_table.php');
    $migration->down();

    expect(Schema::hasTable('run_briefs'))->toBeTrue()
        ->and(Schema::hasColumns('run_briefs', [
            'id',
            'ai_conversation_id',
            'task_id',
            'content',
            'sources',
            'status',
            'error',
            'confirmed_at',
            'created_at',
            'updated_at',
        ]))->toBeTrue();

    $migration->up();

    expect(Schema::hasTable('run_briefs'))->toBeFalse()
        ->and(Schema::hasColumn('agent_runs', 'brief'))->toBeTrue()
        ->and($run->fresh()->brief)->toBe($snapshot);
});
