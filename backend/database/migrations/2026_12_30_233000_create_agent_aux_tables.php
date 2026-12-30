<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_aux_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('date_key', 10)->index();
            $table->longText('buckets_json')->nullable();
            $table->boolean('sound_enabled')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'date_key']);
        });

        Schema::create('agent_aux_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('client_log_id', 64)->nullable()->index();
            $table->string('date_key', 10)->index();
            $table->string('bucket_key', 64);
            $table->string('label', 120);
            $table->unsignedInteger('quota_minutes')->default(0);
            $table->unsignedInteger('used_seconds')->default(0);
            $table->integer('remaining_seconds')->default(0);
            $table->boolean('was_overtime')->default(false);
            $table->string('started_at_wib', 16)->nullable();
            $table->string('ended_at_wib', 16)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'date_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_aux_logs');
        Schema::dropIfExists('agent_aux_states');
    }
};
