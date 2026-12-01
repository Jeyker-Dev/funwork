<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_run_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('type');
            $table->json('payload');
            $table->timestamp('created_at');

            $table->unique(['agent_run_id', 'sequence']);
            $table->index(['agent_run_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_run_events');
    }
};
