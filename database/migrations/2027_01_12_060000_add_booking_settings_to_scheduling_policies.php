<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Booking, reservation fee and clinic payment settings (docs/decisions/booking-fees-design.md section 7, increment 2). Every column is null on
 * the rows that exist, which means "not set here": no row changes its meaning and nothing reads the columns yet, so there is no backfill.
 * `created_by` of the design already exists. Money is in minor units, percentages in basis points.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'approval_mode', 'pay_at_clinic', 'desk_methods', 'cancellation_rule',
        'reservation_fee_type', 'reservation_fee_amount', 'reservation_fee_basis_points', 'reservation_fee_deductible',
        'followup_rule', 'followup_basis_points', 'followup_applies_to', 'followup_scope', 'followup_window_days',
    ];

    public function up(): void
    {
        Schema::table('scheduling_policies', function (Blueprint $table) {
            $table->string('approval_mode', 10)->nullable();
            $table->boolean('pay_at_clinic')->nullable();
            $table->string('cancellation_rule', 16)->nullable();
            $table->string('reservation_fee_type', 8)->nullable();
            $table->bigInteger('reservation_fee_amount')->nullable();
            $table->integer('reservation_fee_basis_points')->nullable();
            $table->boolean('reservation_fee_deductible')->nullable();
            $table->string('followup_rule', 8)->nullable();
            $table->integer('followup_basis_points')->nullable();
            $table->string('followup_applies_to', 20)->nullable();
            $table->string('followup_scope', 8)->nullable();
            $table->integer('followup_window_days')->nullable();
        });
        // The schema builder has no array type.
        DB::statement('ALTER TABLE scheduling_policies ADD COLUMN desk_methods VARCHAR(16)[] NULL');

        // A CHECK passes on NULL, so every branch states what must be there.
        DB::statement("ALTER TABLE scheduling_policies ADD CONSTRAINT scheduling_policies_booking_check CHECK (
            (approval_mode IS NULL OR approval_mode IN ('AUTO', 'MANUAL'))
            AND (cancellation_rule IS NULL OR cancellation_rule IN ('FREE', 'DEADLINE', 'NON_REFUNDABLE'))
            AND (cancellation_rule IS DISTINCT FROM 'DEADLINE' OR free_cancellation_hours IS NOT NULL)
            AND (desk_methods IS NULL OR (cardinality(desk_methods) > 0 AND array_ndims(desk_methods) = 1 AND array_lower(desk_methods, 1) = 1 AND desk_methods <@ ARRAY['CASH', 'CARD', 'BANK_TRANSFER', 'OTHER']::varchar[])))");
        // Type, amount and deductibility belong to one row: the columns that fit the type, and no others.
        DB::statement("ALTER TABLE scheduling_policies ADD CONSTRAINT scheduling_policies_reservation_fee_check CHECK (CASE reservation_fee_type
            WHEN 'FIXED' THEN reservation_fee_amount IS NOT NULL AND reservation_fee_amount > 0 AND reservation_fee_basis_points IS NULL AND reservation_fee_deductible IS NOT NULL
            WHEN 'PERCENT' THEN reservation_fee_basis_points IS NOT NULL AND reservation_fee_basis_points BETWEEN 1 AND 10000 AND reservation_fee_amount IS NULL AND reservation_fee_deductible IS NOT NULL
            ELSE (reservation_fee_type IS NULL OR reservation_fee_type = 'NONE') AND num_nonnulls(reservation_fee_amount, reservation_fee_basis_points, reservation_fee_deductible) = 0
        END)");
        // The follow-up rule is one row's too: an empty period means "any earlier visit", so it cannot also mean "inherit".
        DB::statement("ALTER TABLE scheduling_policies ADD CONSTRAINT scheduling_policies_followup_check CHECK (
            (followup_applies_to IS NULL OR followup_applies_to IN ('FOLLOW_UP_SERVICES', 'ANY_SERVICE'))
            AND (followup_scope IS NULL OR followup_scope IN ('DOCTOR', 'CLINIC'))
            AND (followup_window_days IS NULL OR followup_window_days BETWEEN 1 AND 3650)
            AND CASE followup_rule
                WHEN 'REDUCED' THEN followup_basis_points IS NOT NULL AND followup_basis_points BETWEEN 1 AND 10000 AND num_nonnulls(followup_applies_to, followup_scope) = 2
                WHEN 'WAIVED' THEN followup_basis_points IS NULL AND num_nonnulls(followup_applies_to, followup_scope) = 2
                ELSE (followup_rule IS NULL OR followup_rule = 'STANDARD') AND num_nonnulls(followup_basis_points, followup_applies_to, followup_scope, followup_window_days) = 0
            END)");
    }

    public function down(): void
    {
        // The checks go with their columns.
        Schema::table('scheduling_policies', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
