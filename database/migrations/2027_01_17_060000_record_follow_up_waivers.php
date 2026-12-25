<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Booking fees increment 11 (booking-fees-design.md sections 5 and 7): the completed visit that proved a follow-up, on the accepted terms,
 * and one row per booking whose reservation fee was waived or reduced, never changed. Money in centavos. No backfill: no booking made
 * before this had a follow-up rule applied. Rolling back deletes both records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointment_terms', function (Blueprint $table) {
            $table->foreignUuid('followup_proof_appointment_id')->nullable()->constrained('appointments')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE appointment_terms ADD CONSTRAINT appointment_terms_proof_check CHECK (followup_proof_appointment_id <> appointment_id)');

        Schema::create('reservation_fee_waivers', function (Blueprint $table) {
            $table->foreignUuid('appointment_id')->primary()->constrained('appointments')->restrictOnDelete();
            $table->string('source', 8);
            $table->bigInteger('amount_waived');
            $table->string('reason_code', 40);
            /** The scheduling_policies row whose rule waived it. */
            $table->uuid('policy_id')->nullable();
            $table->foreignUuid('authorized_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE reservation_fee_waivers ADD CONSTRAINT reservation_fee_waivers_values_check CHECK (
            amount_waived > 0 AND reason_code <> '' AND source IN ('POLICY', 'STAFF')
            AND (source <> 'STAFF' OR authorized_by IS NOT NULL))");
        DB::statement('CREATE TRIGGER reservation_fee_waivers_append_only BEFORE UPDATE OR DELETE ON reservation_fee_waivers FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');

        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON reservation_fee_waivers FROM "'.str_replace('"', '""', $appRole).'"');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_fee_waivers');
        DB::statement('ALTER TABLE appointment_terms DROP CONSTRAINT IF EXISTS appointment_terms_proof_check');
        Schema::table('appointment_terms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('followup_proof_appointment_id');
        });
    }
};
