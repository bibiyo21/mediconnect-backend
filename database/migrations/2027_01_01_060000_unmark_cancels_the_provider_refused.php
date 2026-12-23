<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review 6P-3 m-6: the backfill of 2026_12_31_060000 marked every payer cancel of a closed payment, also one the provider had refused.
 * A mark stays only when the request that asked to cancel is the one that closed the payment. Payments still open are not touched: the
 * backfill never marked one, so their mark is from a live cancel.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE payments SET payer_cancel_requested_at = NULL
            WHERE payments.payer_cancel_requested_at IS NOT NULL AND payments.status IN ('CANCELLED', 'EXPIRED', 'FAILED')
            AND EXISTS (SELECT 1 FROM audit_logs c WHERE c.action = 'payments.cancel_requested' AND c.subject_type = 'payment' AND c.subject_id = payments.id::text)
            AND NOT EXISTS (SELECT 1 FROM audit_logs c JOIN audit_logs s
                ON s.subject_type = 'payment' AND s.subject_id = c.subject_id AND s.request_id = c.request_id
                AND s.action = 'payments.status_changed' AND s.changes->>'to' IN ('CANCELLED', 'EXPIRED', 'FAILED')
                WHERE c.action = 'payments.cancel_requested' AND c.subject_type = 'payment' AND c.subject_id = payments.id::text)");
    }

    /** Nothing to undo: rolling 2026_12_31_060000 back drops the column, and running both again gives the same marks. */
    public function down(): void {}
};
