<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review book12 B-4: the amount and currency of every payment are frozen, also of one whose booking has no accepted terms (all of the
 * bookings made with the platform switch off). 2027_01_21_060000 froze them only where terms exist; its trigger stays. No existing row is
 * checked or changed, and no application path rewrites either column. Run at a quiet time and repeat it if it gives up on the lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_payment_amount_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF ROW(OLD.amount, OLD.currency) IS DISTINCT FROM ROW(NEW.amount, NEW.currency) THEN
                    RAISE EXCEPTION 'The amount of payment % cannot be changed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER payments_keep_amount BEFORE UPDATE OF amount, currency ON payments FOR EACH ROW
                EXECUTE FUNCTION forbid_payment_amount_change()
            SQL);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('DROP TRIGGER IF EXISTS payments_keep_amount ON payments');
        DB::statement('DROP FUNCTION IF EXISTS forbid_payment_amount_change()');
    }
};
