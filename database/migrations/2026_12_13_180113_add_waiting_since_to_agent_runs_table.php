<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table): void {
            $table->timestamp('waiting_since')->nullable()->after('started_at');
            $table->index(['status', 'waiting_since']);
        });
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $table): void {
            $table->dropIndex(['status', 'waiting_since']);
            $table->dropColumn('waiting_since');
        });
    }
};
