<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a token sign-in gave the second factor (review-book2 B-3). One device row per sign-in, so a new sign-in starts empty. No backfill:
 * null means not given, so a phone with a role that needs two-step sign-in signs in once more.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->timestampTz('mfa_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropColumn('mfa_verified_at');
        });
    }
};
