<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->foreignId('companion_device_id')
                ->nullable()
                ->after('ai_connection_id')
                ->constrained('companion_devices')
                ->nullOnDelete();
        });

        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->foreignId('companion_device_id')
                ->nullable()
                ->after('ai_conversation_id')
                ->constrained('companion_devices')
                ->nullOnDelete();
            $table->string('device_label')->nullable()->after('model');
            $table->json('files_read')->nullable()->after('device_label');
            $table->json('usage')->nullable()->after('files_read');
            $table->unsignedInteger('last_chunk_sequence')->default(0)->after('usage');
        });
    }

    public function down(): void
    {
        Schema::table('ai_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('companion_device_id');
            $table->dropColumn([
                'device_label',
                'files_read',
                'usage',
                'last_chunk_sequence',
            ]);
        });

        Schema::table('ai_conversations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('companion_device_id');
        });
    }
};
