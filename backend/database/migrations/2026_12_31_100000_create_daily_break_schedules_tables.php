<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_break_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->date('schedule_date')->index();
            $table->unsignedSmallInteger('tahun')->index();
            $table->unsignedTinyInteger('bulan')->index();
            $table->unsignedTinyInteger('day_num');
            $table->string('site', 80)->nullable();
            $table->string('source_sheet')->nullable();
            $table->string('original_filename');
            $table->string('file_path');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->text('notes')->nullable();
            $table->unsignedInteger('total_nakers_count')->default(0);
            $table->unsignedInteger('on_duty_count')->default(0);
            $table->unsignedInteger('tukar_shift_count')->default(0);
            $table->unsignedInteger('tukar_break_count')->default(0);
            $table->unsignedInteger('off_leave_count')->default(0);
            $table->longText('sheets_data')->nullable();
            $table->longText('summary_meta')->nullable();
            $table->foreignId('uploaded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['tahun', 'bulan', 'day_num'], 'daily_break_period_day_idx');
        });

        Schema::create('daily_break_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_break_schedule_id')
                ->constrained('daily_break_schedules')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->date('schedule_date')->index();
            $table->unsignedInteger('row_order')->default(0);
            $table->string('section', 30)->default('CSO');
            $table->string('nama');
            $table->string('norm_nama')->index();
            $table->string('original_nama')->nullable();
            $table->string('username_sip')->nullable()->index();
            $table->string('finger_id', 40)->nullable();
            $table->string('nip', 40)->nullable();
            $table->string('channel')->nullable();
            $table->string('shift_code', 32)->nullable();
            $table->string('original_shift_code', 32)->nullable();
            $table->string('final_schedule_shift', 32)->nullable();
            $table->string('cubicle', 64)->nullable();
            $table->string('break1_start', 16)->nullable();
            $table->string('break1_end', 16)->nullable();
            $table->string('break1_duration', 16)->nullable();
            $table->string('break2_start', 16)->nullable();
            $table->string('break2_end', 16)->nullable();
            $table->string('break2_duration', 16)->nullable();
            $table->string('forecast_break1_start', 16)->nullable();
            $table->string('forecast_break1_end', 16)->nullable();
            $table->string('forecast_break2_start', 16)->nullable();
            $table->string('forecast_break2_end', 16)->nullable();
            $table->string('actual_break1_start', 16)->nullable();
            $table->string('actual_break1_end', 16)->nullable();
            $table->string('actual_break1_duration', 16)->nullable();
            $table->string('actual_break1_status', 40)->nullable();
            $table->string('actual_break1_reason')->nullable();
            $table->string('actual_break2_start', 16)->nullable();
            $table->string('actual_break2_end', 16)->nullable();
            $table->string('actual_break2_duration', 16)->nullable();
            $table->string('actual_break2_status', 40)->nullable();
            $table->string('actual_break2_reason')->nullable();
            $table->string('status_category', 32)->default('ON_DUTY');
            $table->boolean('is_shift_swapped')->default(false);
            $table->boolean('is_break_swapped')->default(false);
            $table->string('swapped_with')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('clock_in', 20)->nullable();
            $table->string('clock_out', 20)->nullable();
            $table->string('status_kehadiran', 64)->nullable();
            $table->timestamps();

            $table->index(['schedule_date', 'norm_nama'], 'daily_break_date_nama_idx');
            $table->index(['daily_break_schedule_id', 'status_category'], 'daily_break_sched_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_break_entries');
        Schema::dropIfExists('daily_break_schedules');
    }
};
