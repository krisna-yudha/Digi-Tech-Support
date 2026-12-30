<?php

namespace App\Jobs;

use App\Services\AuxPushAlertService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendAuxPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 20;

    public function __construct(
        public int $userId,
        public string $dateKey,
        public string $bucketKey,
        public string $milestone,
        public ?string $expectedStartTs = null
    ) {
    }

    public function handle(AuxPushAlertService $alertService): void
    {
        $alertService->processMilestone(
            $this->userId,
            $this->dateKey,
            $this->bucketKey,
            $this->milestone,
            $this->expectedStartTs
        );
    }
}
