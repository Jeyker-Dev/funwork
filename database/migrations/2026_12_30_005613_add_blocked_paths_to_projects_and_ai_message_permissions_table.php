<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->json('blocked_paths')->nullable()->after('due_at');
        });

        Schema::table('ai_message_permissions', function (Blueprint $table): void {
            $table->string('blocked_path', 255)->nullable()->after('folder');
        });
    }

    public function down(): void
    {
        Schema::table('ai_message_permissions', function (Blueprint $table): void {
            $table->dropColumn('blocked_path');
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('blocked_paths');
        });
    }
};
