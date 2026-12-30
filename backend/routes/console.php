<?php

use App\Jobs\RetentionCleanupJob;
use App\Jobs\WeeklyBackupJob;
use App\Services\DailyBreakRetentionService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('break:retention-cleanup', function (DailyBreakRetentionService $service) {
    $res = $service->runRetentionSweep();
    $this->info("Retensi break selesai: {$res['moved_to_trash']} masuk queue sampah, {$res['purged_permanently']} dihapus permanen.");
})->purpose('Jalankan retensi 10 hari -> queue sampah & hapus permanen 2 hari untuk Jadwal Break');

Schedule::job(new WeeklyBackupJob())->weeklyOn(0, '23:55');
Schedule::job(new RetentionCleanupJob())->dailyAt('01:00');
Schedule::command('aux:dispatch-alerts')->everyThirtySeconds()->withoutOverlapping();
