<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Services\SystemRefunds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends one system or approved refund (§24). Idempotent; ReconcilePayments dispatches it again if the job is lost. */
final class ProcessRefund implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public readonly string $refundId)
    {
        $this->onQueue('payments');
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 180, 600];
    }

    public function handle(SystemRefunds $refunds): void
    {
        $refunds->send($this->refundId);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Refund attempt failed', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $this->refundId]);
    }
}
