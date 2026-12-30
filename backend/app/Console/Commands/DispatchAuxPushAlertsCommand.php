<?php

namespace App\Console\Commands;

use App\Services\AuxPushAlertService;
use Illuminate\Console\Command;

class DispatchAuxPushAlertsCommand extends Command
{
    protected $signature = 'aux:dispatch-alerts';

    protected $description = 'Periksa timer AUX aktif dan kirim Web Push alert saat sisa <= 3 menit atau waktu habis';

    public function handle(AuxPushAlertService $alertService): int
    {
        $sent = $alertService->sweepActiveAlerts();
        if ($this->getOutput()->isVerbose()) {
            $this->info("AUX push alerts dispatched: {$sent}");
        }
        return self::SUCCESS;
    }
}
