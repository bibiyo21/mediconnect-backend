<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review of HAG-125, m-2: a closed invitation keeps nothing its address could be tested against. The keyed hash is erased on close, like the
 * encrypted copy. An accepted row stays findable for its person through responded_by.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_member_invitations', fn (Blueprint $table) => $table->char('contact_hash', 64)->nullable()->change());
        DB::statement("UPDATE clinic_member_invitations SET contact_hash = NULL WHERE status NOT IN ('PENDING', 'DECLINED')");
        DB::statement("ALTER TABLE clinic_member_invitations ADD CONSTRAINT clinic_member_invitations_hash_check CHECK ((status IN ('PENDING', 'DECLINED')) = (contact_hash IS NOT NULL))");
    }

    /** The erased hashes cannot come back: closed rows get zeros, which match no address. */
    public function down(): void
    {
        DB::statement('ALTER TABLE clinic_member_invitations DROP CONSTRAINT clinic_member_invitations_hash_check');
        DB::statement("UPDATE clinic_member_invitations SET contact_hash = repeat('0', 64) WHERE contact_hash IS NULL");
        Schema::table('clinic_member_invitations', fn (Blueprint $table) => $table->char('contact_hash', 64)->nullable(false)->change());
    }
};
