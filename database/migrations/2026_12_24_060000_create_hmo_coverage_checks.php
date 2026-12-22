<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coverage checks (Phase 7B-1, database-schema.md §12): one per HMO appointment or walk-in entry. Also adds the foreign key that
 * appointments.hmo_coverage_check_id has waited for since Phase 6 (always null so far).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hmo_coverage_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('hmo_membership_id')->constrained('hmo_memberships')->restrictOnDelete();
            $table->foreignUuid('appointment_id')->nullable()->unique()->constrained('appointments')->restrictOnDelete();
            $table->foreignUuid('walkin_queue_entry_id')->nullable()->unique()->constrained('walkin_queue_entries')->restrictOnDelete();
            $table->foreignUuid('doctor_profile_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->foreignUuid('clinic_location_id')->constrained('clinic_locations')->restrictOnDelete();
            $table->string('status', 12)->default('PENDING');
            $table->string('method', 14)->default('MANUAL_CLINIC');
            $table->boolean('loa_required')->nullable();
            $table->text('loa_reference_encrypted')->nullable();
            $table->foreignUuid('checked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('checked_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->text('notes_encrypted')->nullable();
            $table->foreignId('self_pay_fallback_consent_id')->nullable()->constrained('consent_records')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['clinic_location_id', 'status', 'created_at']);
            $table->index('hmo_membership_id');
        });
        DB::statement("ALTER TABLE hmo_coverage_checks ADD CONSTRAINT hmo_coverage_checks_values_check CHECK (
            status IN ('NOT_CHECKED', 'PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED', 'UNAVAILABLE')
            AND method IN ('MANUAL_CLINIC', 'PROVIDER_API')
            AND num_nonnulls(appointment_id, walkin_queue_entry_id) = 1
            AND (status NOT IN ('VERIFIED', 'REJECTED', 'UNAVAILABLE') OR (checked_by IS NOT NULL AND checked_at IS NOT NULL))
            AND (self_pay_fallback_consent_id IS NULL OR (appointment_id IS NOT NULL AND status IN ('REJECTED', 'UNAVAILABLE'))))");
        DB::statement('ALTER TABLE appointments ADD CONSTRAINT appointments_hmo_coverage_check_fk FOREIGN KEY (hmo_coverage_check_id) REFERENCES hmo_coverage_checks (id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        // Answers and consent links are history: they are not dropped with rows in them (as the 7A-1 migration).
        if (Schema::hasTable('hmo_coverage_checks') && DB::table('hmo_coverage_checks')->exists()) {
            throw new RuntimeException('hmo_coverage_checks has rows; rolling back would destroy coverage history.');
        }
        DB::statement('ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_hmo_coverage_check_fk');
        Schema::dropIfExists('hmo_coverage_checks');
    }
};
