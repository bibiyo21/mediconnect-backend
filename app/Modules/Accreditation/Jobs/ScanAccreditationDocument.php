<?php

namespace App\Modules\Accreditation\Jobs;

use App\Modules\Accreditation\Services\AccreditationDocuments;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Shared\Contracts\MalwareScanner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Scans one accreditation document (D-07). Fails closed: unscanned or SCAN_FAILED files cannot be read or approved. */
final class ScanAccreditationDocument implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public readonly string $documentId)
    {
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function handle(MalwareScanner $scanner, AccreditationDocuments $documents, RecordsAudit $audit, RecordsSecurityEvents $security): void
    {
        $doc = DB::table('hmo_accreditation_documents')->where('id', $this->documentId)->first();
        if ($doc === null || $doc->scan_status !== 'PENDING_SCAN') {
            return;
        }
        $result = $scanner->scan($documents->contents((string) $doc->file_path)); // ScannerUnavailable: retry
        $status = $result->infected ? 'QUARANTINED' : 'CLEAN';

        $changed = DB::table('hmo_accreditation_documents')->where('id', $doc->id)->where('scan_status', 'PENDING_SCAN')->update(['scan_status' => $status, 'updated_at' => now()]);
        if ($changed === 0) {
            return;
        }
        $audit->record('hmo.accreditation_document_scanned', 'hmo_clinic_accreditation', (string) $doc->hmo_clinic_accreditation_id, ['document_id' => $doc->id, 'scan_status' => $status]);
        if ($result->infected) {
            $documents->deleteObject((string) $doc->file_path);
            $security->record(SecurityEventType::MalwareDetected, (string) $doc->uploaded_by, ['document_id' => $doc->id]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::table('hmo_accreditation_documents')->where('id', $this->documentId)->where('scan_status', 'PENDING_SCAN')->update(['scan_status' => 'SCAN_FAILED', 'updated_at' => now()]);
    }
}
