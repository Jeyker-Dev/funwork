<?php

use App\Models\AiMessagePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_message_permissions', function (Blueprint $table): void {
            $table->string('folder', AiMessagePermission::MAX_FOLDER_LENGTH)->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('ai_message_permissions', function (Blueprint $table): void {
            $table->dropColumn('folder');
        });
    }
};
