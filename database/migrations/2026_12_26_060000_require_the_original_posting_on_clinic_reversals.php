<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A reversal of a clinic payment must name the posting it reverses (review 7C-1 L-2): the ledger is append-only, so a missing link stays missing. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_clinic_reversal_check CHECK (
            clinic_payment_id IS NULL OR transaction_type <> 'REVERSAL' OR reverses_transaction_id IS NOT NULL)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payment_transactions DROP CONSTRAINT IF EXISTS payment_transactions_clinic_reversal_check');
    }
};
