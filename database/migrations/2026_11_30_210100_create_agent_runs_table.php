<?php

use App\Enums\AgentRunStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('companion_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->string('agent');
            $table->string('status')->default(AgentRunStatus::Pending->value);
            $table->string('branch_name')->nullable();
            $table->string('acp_session_title')->nullable();
            $table->string('stop_reason')->nullable();
            $table->json('usage')->nullable();
            $table->json('diff_stat')->nullable();
            $table->longText('diff')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamps();

            $table->index(['companion_device_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['task_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_runs');
    }
};
