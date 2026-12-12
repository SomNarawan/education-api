<?php

namespace App\Jobs;

use App\Services\Students\AdvisorEducationWarehouse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncAdvisorWarehouse implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $runId) {}

    public function handle(AdvisorEducationWarehouse $warehouse): void
    {
        $warehouse->publish($this->runId);
    }

    public function failed(): void
    {
        app(AdvisorEducationWarehouse::class)->markFailed($this->runId);
    }
}
