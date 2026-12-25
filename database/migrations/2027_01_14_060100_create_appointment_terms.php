<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a patient accepted when booking (booking-fees-design.md section 7, increment 5): one row per booking, never changed. Money in
 * centavos. No backfill: a booking without a row was made without accepted terms and keeps the rules it has (`policy_snapshot`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_terms', function (Blueprint $table) {
            $table->foreignUuid('appointment_id')->primary()->constrained('appointments')->restrictOnDelete();
            $table->bigInteger('consultation_fee');
            $table->bigInteger('reservation_fee');
            $table->boolean('deductible');
            $table->bigInteger('total_due');
            $table->bigInteger('online_due');
            $table->char('currency', 3);
            $table->string('payment_choice', 16)->nullable();
            $table->string('approval_mode', 10);
            $table->string('cancellation_rule', 16);
            $table->integer('free_cancellation_hours')->nullable();
            /** The scheduling_policies rows in force when the terms were worked out. */
            $table->jsonb('policy_ids');
            $table->timestampTz('accepted_at')->useCurrent();
        });
        DB::statement("ALTER TABLE appointment_terms ADD CONSTRAINT appointment_terms_values_check CHECK (
            consultation_fee >= 0 AND reservation_fee >= 0
            AND total_due = consultation_fee + CASE WHEN deductible THEN 0 ELSE reservation_fee END
            AND (NOT deductible OR reservation_fee <= consultation_fee)
            AND online_due BETWEEN 0 AND total_due
            AND (payment_choice IS NULL OR payment_choice IN ('CLINIC', 'RESERVATION_FEE', 'FULL_ONLINE'))
            AND approval_mode IN ('AUTO', 'MANUAL')
            AND cancellation_rule IN ('FREE', 'DEADLINE', 'NON_REFUNDABLE')
            AND (cancellation_rule <> 'DEADLINE' OR free_cancellation_hours IS NOT NULL)
            AND (free_cancellation_hours IS NULL OR free_cancellation_hours >= 0))");
        DB::statement('CREATE TRIGGER appointment_terms_append_only BEFORE UPDATE OR DELETE ON appointment_terms FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');

        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON appointment_terms FROM "'.str_replace('"', '""', $appRole).'"');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_terms');
    }
};
