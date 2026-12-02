<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companion_devices', function (Blueprint $table): void {
            $table->json('agent_models')->nullable()->after('agents');
        });

        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->string('agent_model_id', 100)->nullable()->after('companion_device_id');
        });

        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->unsignedInteger('pickup_ms')->nullable()->after('last_chunk_sequence');
            $table->unsignedInteger('setup_ms')->nullable()->after('pickup_ms');
            $table->unsignedInteger('answer_ms')->nullable()->after('setup_ms');
        });
    }

    public function down(): void
    {
        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->dropColumn([
                'pickup_ms',
                'setup_ms',
                'answer_ms',
            ]);
        });

        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->dropColumn('agent_model_id');
        });

        Schema::table('companion_devices', function (Blueprint $table): void {
            $table->dropColumn('agent_models');
        });
    }
};
