<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A check's card and its visit must belong to the same patient (database-schema.md §12, sec-hmo7b1 L-5): composite foreign keys. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hmo_coverage_checks', fn (Blueprint $table) => $table->uuid('patient_profile_id')->nullable());
        DB::statement('UPDATE hmo_coverage_checks c SET patient_profile_id = m.patient_profile_id FROM hmo_memberships m WHERE m.id = c.hmo_membership_id');
        DB::statement('ALTER TABLE hmo_coverage_checks ALTER COLUMN patient_profile_id SET NOT NULL');
        DB::statement('ALTER TABLE appointments ADD CONSTRAINT appointments_id_patient_unique UNIQUE (id, patient_profile_id)');
        DB::statement('ALTER TABLE walkin_queue_entries ADD CONSTRAINT walkin_queue_entries_id_patient_unique UNIQUE (id, patient_profile_id)');
        foreach (['membership' => ['hmo_membership_id', 'hmo_memberships'], 'appointment' => ['appointment_id', 'appointments'], 'walkin' => ['walkin_queue_entry_id', 'walkin_queue_entries']] as $name => [$column, $table]) {
            DB::statement("ALTER TABLE hmo_coverage_checks ADD CONSTRAINT hmo_coverage_checks_{$name}_patient_fk FOREIGN KEY ({$column}, patient_profile_id) REFERENCES {$table} (id, patient_profile_id) ON DELETE RESTRICT");
        }
    }

    public function down(): void
    {
        Schema::table('hmo_coverage_checks', fn (Blueprint $table) => $table->dropColumn('patient_profile_id'));
        DB::statement('ALTER TABLE appointments DROP CONSTRAINT appointments_id_patient_unique');
        DB::statement('ALTER TABLE walkin_queue_entries DROP CONSTRAINT walkin_queue_entries_id_patient_unique');
    }
};
