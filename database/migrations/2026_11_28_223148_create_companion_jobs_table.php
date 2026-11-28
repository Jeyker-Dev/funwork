<?php

use App\Enums\CompanionJobStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companion_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('companion_device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->json('payload');
            $table->string('status')->default(CompanionJobStatus::Pending->value);
            $table->json('result')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['companion_device_id', 'status', 'expires_at']);
            $table->index(['status', 'expires_at']);
            $table->index(['user_id', 'companion_device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companion_jobs');
    }
};
