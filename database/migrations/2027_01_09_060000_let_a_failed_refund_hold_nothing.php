<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review 6P-10 (docs/decisions/refund-state-model.md section 6): FAILED means that nothing was sent, nothing is on its way and a person knows.
 * Older rows are put right first; then PostgreSQL enforces it.
 *
 * Reconciliation now has one refund query, Refund::due(), and `ix_refunds_due` holds the rows it can return, by `updated_at`. Refused refunds
 * pile up until the owner decides what Finance may do with them (O-1), and settled ones for ever, so neither may be scanned every five
 * minutes. It replaces the indexes of the separate queries, which nothing reads any more.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->repair();
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_failed_check CHECK (status <> 'FAILED' OR (returns_seen = 0 AND returns_pending = 0 AND needs_review_at IS NOT NULL))");
        DB::statement("CREATE INDEX ix_refunds_due ON refunds (updated_at)
            WHERE status IN ('APPROVED', 'PROCESSING', 'FAILED') OR review_reason = 'RETURNED_TWICE' OR returns_pending <> 0 OR watch_until IS NOT NULL");
        DB::statement('DROP INDEX ix_refunds_watched');
        DB::statement('DROP INDEX ix_refunds_returns_pending');
    }

    /** Data only, safe to repeat, and nothing is posted: the next check asks the provider and books what was sent. */
    public function repair(): void
    {
        // Refused, yet something was sent or is on its way: followed again.
        DB::statement("UPDATE refunds SET status = 'PROCESSING', needs_review_at = NULL, review_reason = NULL, resent_at = now()
            WHERE status = 'FAILED' AND (returns_seen <> 0 OR returns_pending <> 0)");
        // The provider had acknowledged it before the submissions were counted: it is on its way, so it is not submitted again.
        DB::statement("UPDATE refunds SET returns_pending = 1 << COALESCE(followed_attempt, send_attempt)::integer
            WHERE status = 'PROCESSING' AND provider_refund_id IS NOT NULL AND returns_seen = 0 AND returns_pending = 0");
        DB::statement("UPDATE refunds SET watch_until = COALESCE(watch_until, now() + interval '30 days'),
                needs_review_at = COALESCE(needs_review_at, now()), review_reason = COALESCE(review_reason, 'REFUSED')
            WHERE status = 'FAILED'");
    }

    /** The repaired rows stay as they are: they are true with or without the constraint. */
    public function down(): void
    {
        DB::statement('CREATE INDEX ix_refunds_returns_pending ON refunds (updated_at) WHERE returns_pending <> 0');
        DB::statement('CREATE INDEX ix_refunds_watched ON refunds (watch_until) WHERE watch_until IS NOT NULL');
        DB::statement('DROP INDEX ix_refunds_due');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_failed_check');
    }
};
