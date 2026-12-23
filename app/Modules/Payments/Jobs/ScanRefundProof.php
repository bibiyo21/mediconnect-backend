<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Payments\Services\FinanceActions;
use App\Shared\Contracts\MalwareScanner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Scans the proof of one manual return (D-07, D-10f). Fails closed: an unscanned proof cannot be read or approved. */
final class ScanRefundProof implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public readonly string $actionId)
    {
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function handle(MalwareScanner $scanner, FinanceActions $actions, RecordsAudit $audit, RecordsSecurityEvents $security): void
    {
        $row = DB::table('refund_actions')->where('id', $this->actionId)->first();
        if ($row === null || $row->proof_scan_status !== 'PENDING_SCAN') {
            return;
        }
        $result = $scanner->scan($actions->contents((string) $row->proof_path)); // ScannerUnavailable: retry
        $status = $result->infected ? 'QUARANTINED' : 'CLEAN';

        $changed = DB::transaction(function () use ($row, $status, $result, $audit, $security): bool {
            if (DB::table('refund_actions')->where('id', $row->id)->where('proof_scan_status', 'PENDING_SCAN')->update(['proof_scan_status' => $status, 'updated_at' => now()]) === 0) {
                return false;
            }
            $audit->record('refunds.proof_scanned', 'refund', (string) $row->refund_id, ['action_id' => $row->id, 'scan_status' => $status]);
            if ($result->infected) {
                $security->record(SecurityEventType::MalwareDetected, (string) $row->requested_by, ['document_id' => $row->id]);
            }

            return true;
        });
        if ($changed && $result->infected) {
            $actions->deleteObject((string) $row->proof_path);
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::table('refund_actions')->where('id', $this->actionId)->where('proof_scan_status', 'PENDING_SCAN')->update(['proof_scan_status' => 'SCAN_FAILED', 'updated_at' => now()]);
    }
}
