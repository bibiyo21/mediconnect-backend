<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7A-4. Memberships are retired, never deleted (sec-hmo7a1 L-4, §22.16), so uniqueness covers live rows only. Acceptance and
 * accreditation rows record who created them (the reviewer must be somebody else) and are ended by status, so their unique keys cover
 * live rows only. Documents keep their content type and size. The application role loses DELETE on all four tables.
 */
return new class extends Migration
{
    private const TABLES = ['hmo_memberships', 'hmo_doctor_acceptance', 'hmo_clinic_accreditations', 'hmo_accreditation_documents'];

    public function up(): void
    {
        Schema::table('hmo_memberships', fn (Blueprint $t) => $t->timestampTz('retired_at')->nullable());
        DB::statement('DROP INDEX uq_membership');
        DB::statement('CREATE UNIQUE INDEX uq_membership ON hmo_memberships (patient_profile_id, hmo_id, membership_number_hash) WHERE hmo_id IS NOT NULL AND retired_at IS NULL');

        Schema::table('hmo_doctor_acceptance', function (Blueprint $t) {
            $t->foreignUuid('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('review_note')->nullable();
        });
        DB::statement('ALTER TABLE hmo_doctor_acceptance DROP CONSTRAINT uq_hmo_doctor_acceptance');
        DB::statement("CREATE UNIQUE INDEX uq_hmo_doctor_acceptance ON hmo_doctor_acceptance (doctor_profile_id, hmo_id, hmo_plan_id, clinic_location_id, consultation_type, effective_from)
            NULLS NOT DISTINCT WHERE verification_status NOT IN ('REJECTED', 'EXPIRED')");

        Schema::table('hmo_clinic_accreditations', fn (Blueprint $t) => $t->foreignUuid('created_by')->nullable()->constrained('users')->restrictOnDelete());
        DB::statement("CREATE UNIQUE INDEX uq_hmo_clinic_accreditation ON hmo_clinic_accreditations (clinic_location_id, hmo_id, effective_from) WHERE verification_status IN ('PENDING', 'VERIFIED')");

        Schema::table('hmo_accreditation_documents', function (Blueprint $t) {
            $t->string('mime_type', 100)->nullable();
            $t->integer('size_bytes')->nullable();
        });

        foreach (self::TABLES as $table) {
            $this->privilege('REVOKE DELETE, TRUNCATE ON %s FROM %s', $table);
        }
    }

    /** Refuses once a membership was retired or a document stored: the old unique key could not hold them and their type would be lost. */
    public function down(): void
    {
        if (DB::table('hmo_memberships')->whereNotNull('retired_at')->exists() || DB::table('hmo_accreditation_documents')->exists()
            || DB::table('hmo_doctor_acceptance')->exists() || DB::table('hmo_clinic_accreditations')->exists()) {
            throw new RuntimeException('Refusing to roll back: HMO membership, acceptance or accreditation history exists.');
        }
        foreach (self::TABLES as $table) {
            $this->privilege('GRANT DELETE ON %s TO %s', $table);
        }
        Schema::table('hmo_accreditation_documents', fn (Blueprint $t) => $t->dropColumn(['mime_type', 'size_bytes']));
        DB::statement('DROP INDEX uq_hmo_clinic_accreditation');
        Schema::table('hmo_clinic_accreditations', fn (Blueprint $t) => $t->dropConstrainedForeignId('created_by'));
        DB::statement('DROP INDEX uq_hmo_doctor_acceptance');
        Schema::table('hmo_doctor_acceptance', function (Blueprint $t) {
            $t->dropConstrainedForeignId('created_by');
            $t->dropColumn('review_note');
        });
        DB::statement('ALTER TABLE hmo_doctor_acceptance ADD CONSTRAINT uq_hmo_doctor_acceptance UNIQUE NULLS NOT DISTINCT
            (doctor_profile_id, hmo_id, hmo_plan_id, clinic_location_id, consultation_type, effective_from)');
        DB::statement('DROP INDEX uq_membership');
        DB::statement('CREATE UNIQUE INDEX uq_membership ON hmo_memberships (patient_profile_id, hmo_id, membership_number_hash) WHERE hmo_id IS NOT NULL');
        Schema::table('hmo_memberships', fn (Blueprint $t) => $t->dropColumn('retired_at'));
    }

    private function privilege(string $sql, string $table): void
    {
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement(sprintf($sql, $table, '"'.str_replace('"', '""', $appRole).'"'));
        }
    }
};
