<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companion_devices', function (Blueprint $table): void {
            $table->json('linked_project_ids')->nullable()->after('agents');
        });
    }

    public function down(): void
    {
        Schema::table('companion_devices', function (Blueprint $table): void {
            $table->dropColumn('linked_project_ids');
        });
    }
};
