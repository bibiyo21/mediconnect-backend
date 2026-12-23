<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review 6P-6 M-1: `send_attempt` is the highest submission number used and is never lowered; `followed_attempt` is the one being
 * followed (null: the highest). `watch_until` keeps a settled refund with more than one return possible under check, and
 * `review_reason` says why `needs_review_at` is set. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->smallInteger('followed_attempt')->nullable();
            $table->timestampTz('watch_until')->nullable();
            $table->string('review_reason', 40)->nullable();
        });
        // A number lowered before this migration is restored from the approved resends.
        DB::statement("UPDATE refunds r SET followed_attempt = r.send_attempt, send_attempt = a.used
            FROM (SELECT refund_id, 1 + count(*) AS used FROM refund_actions WHERE action = 'RESEND' AND status = 'APPROVED' GROUP BY refund_id) a
            WHERE a.refund_id = r.id AND a.used > r.send_attempt");
        DB::statement("UPDATE refunds SET watch_until = COALESCE(returned_manually_at, resent_at) + interval '30 days'
            WHERE returned_manually_at IS NOT NULL OR resent_at IS NOT NULL");
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_followed_check CHECK (followed_attempt IS NULL OR followed_attempt BETWEEN 1 AND send_attempt)');
        DB::statement('CREATE INDEX ix_refunds_watched ON refunds (watch_until) WHERE watch_until IS NOT NULL');
    }

    /** Do not roll back once a refund was sent again: the numbers used at the provider would be lost (financial-ledger.md). */
    public function down(): void
    {
        DB::statement('DROP INDEX ix_refunds_watched');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_followed_check');
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn(['followed_attempt', 'watch_until', 'review_reason']));
    }
};
