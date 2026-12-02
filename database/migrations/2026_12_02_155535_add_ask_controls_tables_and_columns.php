<?php

use App\Enums\AgentPermissionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->json('tools_used')->nullable()->after('files_read');
        });

        Schema::create('ai_message_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ai_message_id')->constrained('ai_messages')->cascadeOnDelete();
            $table->string('acp_request_id', 128);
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

            $table->unique(['ai_message_id', 'acp_request_id']);
            $table->index(['ai_message_id', 'status', 'delivered_at']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_message_permissions');

        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->dropColumn('tools_used');
        });
    }
};
