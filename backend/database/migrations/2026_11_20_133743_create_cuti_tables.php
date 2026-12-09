<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cuti_kuotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nama')->index();
            $table->string('site')->default('SMG');
            $table->string('gender')->nullable();
            $table->string('layanan')->nullable()->index();
            $table->integer('tahun')->default(2026)->index();
            $table->integer('hak_cuti')->default(12);
            $table->integer('cuti_diambil')->default(0);
            $table->integer('sisa_cuti')->default(12);
            $table->string('status_cuti')->default('SISA CUTI AMAN')->index();
            $table->string('keterangan')->nullable();
            $table->decimal('kehadiran_pct', 6, 2)->default(100.00);
            $table->decimal('ketepatan_hadir_pct', 6, 2)->default(100.00);
            $table->integer('total_late_minutes')->default(0);
            $table->integer('total_ctd')->default(0);
            $table->json('monthly_usage')->nullable();
            $table->timestamps();
        });

        Schema::create('cuti_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nama')->index();
            $table->string('layanan')->nullable();
            $table->string('request_type')->default('CUTI_TAHUNAN'); // CUTI_TAHUNAN, REQ_OFF, CTD
            $table->date('start_date');
            $table->date('end_date');
            $table->json('dates_requested')->nullable();
            $table->json('dates_approved')->nullable();
            $table->integer('total_days')->default(1);
            $table->text('alasan')->nullable();
            $table->decimal('kehadiran_pct', 6, 2)->default(100.00);
            $table->decimal('ketepatan_hadir_pct', 6, 2)->default(100.00);
            $table->integer('late_minutes')->default(0);
            $table->string('status')->default('PENDING')->index(); // PENDING, APPROVED_SESUAI, APPROVED_SWITCH, REJECTED
            $table->text('switch_notes')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cuti_requests');
        Schema::dropIfExists('cuti_kuotas');
    }
};
