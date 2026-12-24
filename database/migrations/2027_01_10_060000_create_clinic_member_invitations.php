<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HAG-125 (review userscope M-1): a person accepts an invitation before they become a clinic member. Additive: clinic_members is not changed
 * and existing members stay as they are.
 *
 * An invitation is addressed to an email or mobile, never to an account, so a known and an unknown address are stored the same way. The
 * address is kept as a keyed hash (to find it for its owner) and, only while the clinic still sees the invitation as waiting, encrypted
 * (to show the manager what they typed). No readable address is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_member_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignUuid('clinic_location_id')->nullable()->constrained('clinic_locations')->restrictOnDelete();
            $table->string('member_role', 20);
            $table->string('contact_type', 6);
            $table->char('contact_hash', 64);
            $table->text('contact_encrypted')->nullable();
            $table->string('status', 10)->default('PENDING');
            $table->foreignUuid('invited_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->foreignUuid('responded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('clinic_member_id')->nullable()->constrained('clinic_members')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_location_in_clinic_fk FOREIGN KEY (clinic_id, clinic_location_id) REFERENCES clinic_locations (clinic_id, id) ON DELETE RESTRICT');
        DB::statement("ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_role_check CHECK (member_role IN ('CLINIC_MANAGER', 'CLINIC_STAFF'))");
        DB::statement("ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_contact_type_check CHECK (contact_type IN ('EMAIL', 'MOBILE'))");
        DB::statement("ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_status_check CHECK (status IN ('PENDING', 'ACCEPTED', 'DECLINED', 'WITHDRAWN', 'EXPIRED'))");
        // DECLINED stays "waiting" for the clinic until it expires or is withdrawn, so it keeps the address; a closed one does not.
        DB::statement("ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_address_check CHECK ((status IN ('PENDING', 'DECLINED')) = (contact_encrypted IS NOT NULL))");
        DB::statement("ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_accepted_check CHECK (status <> 'ACCEPTED' OR (responded_by IS NOT NULL AND clinic_member_id IS NOT NULL))");
        // One waiting invitation per address and clinic scope; its leading column also serves the clinic's list.
        DB::statement("CREATE UNIQUE INDEX clinic_member_invitations_waiting ON clinic_member_invitations (clinic_id, contact_hash, COALESCE(clinic_location_id, '00000000-0000-0000-0000-000000000000'::uuid)) WHERE status IN ('PENDING', 'DECLINED')");
        // The invited person's own list, by the hash of their verified contacts.
        DB::statement("CREATE INDEX clinic_member_invitations_contact ON clinic_member_invitations (contact_hash) WHERE status = 'PENDING'");
        // The expiry sweep.
        DB::statement("CREATE INDEX clinic_member_invitations_due ON clinic_member_invitations (expires_at) WHERE status IN ('PENDING', 'DECLINED')");
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_member_invitations');
    }
};
