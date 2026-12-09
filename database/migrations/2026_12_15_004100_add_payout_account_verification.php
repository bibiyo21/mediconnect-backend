<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Second-person verification of a doctor's payout account (HAG-83, review-payouts M-2). `verified_at` already exists; this adds who. PostgreSQL
 * enforces: verified_at and verified_by are set together, the verifier is never the person who set the account, and a verification can never
 * be changed or cleared once made (a changed destination is a new row, which starts unverified). Existing accounts stay unverified, so they
 * must be verified once before they are paid. down() drops verified_by and keeps verified_at, so the verifier's identity is lost on a rollback (development
 * only, as with the earlier payout migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payout_accounts', function (Blueprint $table) {
            $table->foreignUuid('verified_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE payout_accounts ADD CONSTRAINT payout_accounts_verification_check CHECK (
            (verified_at IS NULL) = (verified_by IS NULL) AND (verified_by IS NULL OR verified_by <> created_by))');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_payout_account_unverify() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF OLD.verified_at IS NOT NULL AND (NEW.verified_at IS DISTINCT FROM OLD.verified_at OR NEW.verified_by IS DISTINCT FROM OLD.verified_by) THEN
                    RAISE EXCEPTION 'payout_accounts % is already verified; the verification cannot change', OLD.id USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER payout_accounts_verification_fixed BEFORE UPDATE OF verified_at, verified_by ON payout_accounts FOR EACH ROW EXECUTE FUNCTION forbid_payout_account_unverify()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS payout_accounts_verification_fixed ON payout_accounts');
        DB::statement('DROP FUNCTION IF EXISTS forbid_payout_account_unverify()');
        DB::statement('ALTER TABLE payout_accounts DROP CONSTRAINT IF EXISTS payout_accounts_verification_check');
        Schema::table('payout_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('verified_by'));
    }
};
