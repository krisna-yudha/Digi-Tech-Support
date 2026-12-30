<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_break_schedules', function (Blueprint $table) {
            $table->timestamp('retain_until')->nullable()->after('uploaded_by')->index();
            $table->string('trash_source', 32)->nullable()->after('retain_until');
            $table->foreignId('trashed_by')
                ->nullable()
                ->after('trash_source')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('purge_after')->nullable()->after('trashed_by')->index();
            $table->softDeletes();
        });

        // Backfill retain_until (10 hari sejak uploaded/created_at) untuk jadwal eksisting
        DB::table('daily_break_schedules')
            ->select(['id', 'created_at'])
            ->whereNull('retain_until')
            ->orderBy('id')
            ->each(function ($row) {
                $base = $row->created_at ? Carbon::parse($row->created_at) : Carbon::now();
                DB::table('daily_break_schedules')
                    ->where('id', $row->id)
                    ->update(['retain_until' => $base->copy()->addDays(10)]);
            });
    }

    public function down(): void
    {
        Schema::table('daily_break_schedules', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropIndex(['purge_after']);
            $table->dropForeign(['trashed_by']);
            $table->dropIndex(['retain_until']);
            $table->dropColumn(['retain_until', 'trash_source', 'trashed_by', 'purge_after']);
        });
    }
};
