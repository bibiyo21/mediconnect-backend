<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-10g (HAG-111): a second return is settled outside the system. `returns_seen` and `returns_handled` are bit sets (bit 0: returned by
 * hand; bit n: submission n), so that only a return nobody has handled flags the refund again. Additive; nothing posts to the ledger.
 */
return new class extends Migration
{
    private const MANUAL = "(method IS NOT NULL AND method IN ('BANK_TRANSFER', 'E_WALLET', 'CASH', 'CHECK', 'OTHER')
                AND reference IS NOT NULL AND returned_on IS NOT NULL AND proof_path IS NOT NULL
                AND proof_scan_status IS NOT NULL AND proof_scan_status IN ('PENDING_SCAN', 'CLEAN', 'QUARANTINED', 'SCAN_FAILED'))";

    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->integer('returns_seen')->default(0);
            $table->integer('returns_handled')->default(0);
            $table->timestampTz('handled_outside_at')->nullable();
        });
        DB::statement('CREATE INDEX ix_refunds_handled_outside ON refunds (handled_outside_at) WHERE handled_outside_at IS NOT NULL');
        Schema::table('refund_actions', fn (Blueprint $table) => $table->integer('returns_covered')->nullable());
        $this->actions("'CLOSE', 'RESEND', 'MANUAL_RETURN', 'HANDLED_OUTSIDE'", "AND (action <> 'HANDLED_OUTSIDE' OR (reference IS NOT NULL AND returned_on IS NOT NULL))");
    }

    /** Fails while a HANDLED_OUTSIDE request exists: deleting financial records is not a rollback step. */
    public function down(): void
    {
        $this->actions("'CLOSE', 'RESEND', 'MANUAL_RETURN'", '');
        Schema::table('refund_actions', fn (Blueprint $table) => $table->dropColumn('returns_covered'));
        DB::statement('DROP INDEX ix_refunds_handled_outside');
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn(['returns_seen', 'returns_handled', 'handled_outside_at']));
    }

    private function actions(string $actions, string $extra): void
    {
        $manual = self::MANUAL;
        DB::statement('ALTER TABLE refund_actions DROP CONSTRAINT refund_actions_values_check');
        DB::statement("ALTER TABLE refund_actions ADD CONSTRAINT refund_actions_values_check CHECK (
            action IN ({$actions}) AND status IN ('PENDING', 'APPROVED', 'REJECTED')
            AND (status = 'PENDING') = (decided_at IS NULL)
            AND (status <> 'APPROVED' OR (decided_by IS NOT NULL AND decided_by <> requested_by))
            AND (action <> 'MANUAL_RETURN' OR {$manual}) {$extra})");
    }
};
