<?php

use App\Services\DailyBreakImportService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('daily_break_schedules') || !Schema::hasTable('daily_break_entries')) {
            return;
        }

        app(DailyBreakImportService::class)->reparseStoredSchedules();
    }

    public function down(): void
    {
        // Penyesuaian non-destruktif; tidak perlu rollback skema.
    }
};
