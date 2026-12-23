<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Review 6P-6 m-3: what the provider reported for an entry whose amount cannot be booked (for example no currency). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->bigInteger('reported_amount')->nullable();
            $table->string('reported_currency', 10)->nullable();
        });
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_reported_check CHECK (reported_amount IS NULL OR reported_amount > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_reported_check');
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn(['reported_amount', 'reported_currency']));
    }
};
