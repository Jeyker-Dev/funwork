<?php

use App\Enums\AgentPermissionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_run_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_run_id')->constrained()->cascadeOnDelete();
            $table->string('acp_request_id');
            $table->string('title', 500);
            $table->string('kind', 64);
            $table->json('options');
            $table->string('status')->default(AgentPermissionStatus::Pending->value);
            $table->string('chosen_option_id')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['agent_run_id', 'acp_request_id']);
            $table->index(['agent_run_id', 'status', 'delivered_at']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_run_permissions');
    }
};
