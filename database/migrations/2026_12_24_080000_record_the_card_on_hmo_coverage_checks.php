<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What the clinic was asked about stays on the check, so the card may be edited once its visit ended (verify-hmo7b1fix m-3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hmo_coverage_checks', function (Blueprint $table) {
            $table->string('card_last4', 4)->nullable();
            $table->text('card_plan_name')->nullable();
            $table->date('card_valid_from')->nullable();
            $table->date('card_valid_until')->nullable();
        });
        DB::statement('UPDATE hmo_coverage_checks c SET card_last4 = m.membership_number_last4, card_valid_from = m.valid_from, card_valid_until = m.valid_until,
            card_plan_name = (SELECT p.plan_name FROM hmo_plans p WHERE p.id = m.hmo_plan_id) FROM hmo_memberships m WHERE m.id = c.hmo_membership_id');
    }

    public function down(): void
    {
        Schema::table('hmo_coverage_checks', fn (Blueprint $table) => $table->dropColumn(['card_last4', 'card_plan_name', 'card_valid_from', 'card_valid_until']));
    }
};
