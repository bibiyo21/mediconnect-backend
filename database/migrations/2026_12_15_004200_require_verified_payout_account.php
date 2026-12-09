<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A payout can only name a verified account, enforced by PostgreSQL as well as by the application (HAG-83, review-payoutverify m-1), like the
 * maker-checker CHECK. The trigger fires when a payout is inserted, and when its status moves to APPROVED, PROCESSING or PAID. Rows that
 * already exist are not touched: a legacy DRAFT or APPROVED payout to an account that was never verified stays as it is, and can only move on
 * after that account has been verified (the application refuses it earlier, with 409 payout_account_unverified).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION require_verified_payout_account() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.status NOT IN ('APPROVED', 'PROCESSING', 'PAID') THEN
                    RETURN NEW;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM payout_accounts WHERE id = NEW.payout_account_id AND verified_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'doctor_payouts % names a payout account that is not verified', NEW.id USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER doctor_payouts_account_verified BEFORE INSERT OR UPDATE OF status ON doctor_payouts FOR EACH ROW EXECUTE FUNCTION require_verified_payout_account()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS doctor_payouts_account_verified ON doctor_payouts');
        DB::statement('DROP FUNCTION IF EXISTS require_verified_payout_account()');
    }
};
