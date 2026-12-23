<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->string('plan_warning', 255)->nullable()->after('error');
            $table->json('plan_changes')->nullable()->after('plan_warning');
        });
    }

    public function down(): void
    {
        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->dropColumn([
                'plan_warning',
                'plan_changes',
            ]);
        });
    }
};
