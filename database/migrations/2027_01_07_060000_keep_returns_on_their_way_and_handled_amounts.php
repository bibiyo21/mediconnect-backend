<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review 6P-8. `returns_pending` keeps a return still on its way apart from one that was sent (`returns_seen`). A HANDLED_OUTSIDE request
 * stores the amount the provider named when it was asked, and the refund the amount that was handled. Also fills `review_reason` for refunds
 * flagged before that column existed (n-4) and flags closed entries for which an amount had already been named (m-2). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->integer('returns_pending')->default(0);
            $table->bigInteger('handled_amount')->nullable();
            $table->string('handled_currency', 10)->nullable();
        });
        Schema::table('refund_actions', function (Blueprint $table) {
            $table->bigInteger('reported_amount')->nullable();
            $table->string('reported_currency', 10)->nullable();
        });
        // Reconciliation reads these hourly; almost no row has a return on its way.
        DB::statement('CREATE INDEX ix_refunds_returns_pending ON refunds (updated_at) WHERE returns_pending <> 0');
        $this->backfill();
    }

    /** Fills the new columns and reasons for rows that exist already. Data only, safe to repeat. */
    public function backfill(): void
    {
        DB::statement('UPDATE refunds SET handled_amount = reported_amount, handled_currency = reported_currency
            WHERE handled_outside_at IS NOT NULL AND amount = 0');
        DB::statement("UPDATE refunds r SET review_reason = (SELECT a.changes->>'why' FROM audit_logs a
                WHERE a.action = 'refunds.needs_review' AND a.subject_type = 'refund' AND a.subject_id = r.id::text
                ORDER BY a.occurred_at DESC, a.id DESC LIMIT 1)
            WHERE r.needs_review_at IS NOT NULL AND r.review_reason IS NULL");
        DB::statement("UPDATE refunds SET needs_review_at = now(), review_reason = 'REPORTED_AFTER_CLOSE'
            WHERE status = 'CLOSED' AND amount = 0 AND reported_amount IS NOT NULL AND handled_outside_at IS NULL AND needs_review_at IS NULL");
    }

    /** Do not roll back once an entry was handled: the handled amount and what was asked would be lost (financial-ledger.md). */
    public function down(): void
    {
        DB::statement('DROP INDEX ix_refunds_returns_pending');
        Schema::table('refund_actions', fn (Blueprint $table) => $table->dropColumn(['reported_amount', 'reported_currency']));
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn(['returns_pending', 'handled_amount', 'handled_currency']));
    }
};
