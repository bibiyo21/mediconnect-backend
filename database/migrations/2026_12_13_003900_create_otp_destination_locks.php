<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rising per-destination OTP lock (HAG-65). One row per destination hash (never the address): how many locks in a row
 * (`strikes`), when the current one ends and when it began. Written only under the destination advisory lock. Failures are
 * still counted from otp_challenges.attempts; a lock starts a fresh count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_destination_locks', function (Blueprint $table) {
            $table->string('destination_hash', 64)->primary();
            $table->smallInteger('strikes');
            $table->timestampTz('locked_at');
            $table->timestampTz('locked_until');
            $table->timestampTz('updated_at')->useCurrent();
        });
        DB::statement('ALTER TABLE otp_destination_locks ADD CONSTRAINT otp_destination_locks_values_check CHECK (strikes >= 1 AND locked_until > locked_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_destination_locks');
    }
};
