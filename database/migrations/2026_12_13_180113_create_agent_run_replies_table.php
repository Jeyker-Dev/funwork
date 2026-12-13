<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_run_replies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['agent_run_id', 'delivered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_run_replies');
    }
};
