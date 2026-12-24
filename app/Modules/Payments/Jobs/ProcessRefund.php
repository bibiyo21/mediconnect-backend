<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Services\SystemRefunds;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one system or approved refund (§24). Idempotent; ReconcilePayments dispatches it again if the job is lost. At most one waits per
 * refund, so a queue that is behind does not fill with copies; a running one does not stop the next. The lock expires, so a job lost from the
 * queue holds its refund back no longer than that.
 */
final class ProcessRefund implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $refundId)
    {
        $this->onQueue('payments');
        $this->afterCommit();
    }

    /**
     * For a caller whose decision has already committed: a queue that cannot take the job is reported, not turned into an error for a
     * decision that counts. ReconcilePayments sends it.
     */
    public static function dispatchOrReport(string $refundId): void
    {
        rescue(function () use ($refundId): void {
            self::dispatch($refundId); // a statement, so the push happens here, inside rescue
        });
    }

    public function uniqueId(): string
    {
        return $this->refundId;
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
