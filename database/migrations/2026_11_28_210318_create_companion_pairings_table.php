<?php

use App\Enums\CompanionPairingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companion_pairings', function (Blueprint $table): void {
            $table->id();
            $table->string('user_code', 16)->unique();
            $table->string('device_code_hash', 64)->unique();
            $table->string('device_name');
            $table->string('platform');
            $table->string('companion_version');
            $table->string('status')->default(CompanionPairingStatus::Pending->value);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('companion_device_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companion_pairings');
    }
};
