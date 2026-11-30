<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Services\DepositDistributionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class DistributeDepositFundsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public ?string $jobRunId = null,
        public ?string $tenantId = null,
    ) {}

    public function handle(DepositDistributionService $service): void
    {
        $run = $this->jobRunId ? JobRun::find($this->jobRunId) : null;
        $run?->markRunning();

        try {
            $results = $service->distribute($this->tenantId);
        } catch (Throwable $e) {
            $run?->markFailed($e->getMessage());
            throw $e;
        }

        $run?->markCompleted([
            'distributedCount' => count($results),
            'distributed' => $results,
        ]);
    }

    public function failed(Throwable $e): void
    {
        $run = $this->jobRunId ? JobRun::find($this->jobRunId) : null;
        $run?->markFailed($e->getMessage());
    }
}
