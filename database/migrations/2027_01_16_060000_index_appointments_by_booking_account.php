<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Booking fees increment 7: the per-account limits (pay at clinic, and the older HMO one) count one account's upcoming bookings inside the
 * booking transaction, with the account lock held. Nothing indexed `booked_by_user_id`: at 200,000 rows that count read the whole table
 * (42 ms); with this index it takes 0.7 ms. No data changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->index(['booked_by_user_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['booked_by_user_id', 'starts_at']);
        });
    }
};
