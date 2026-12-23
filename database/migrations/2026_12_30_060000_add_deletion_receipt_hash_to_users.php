<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Review 6W-7 m-2: SHA-256 of the random value a client sends with its deletion request, so it can ask whether the request arrived
 * without signing in (which would cancel it). Cleared when the request is cancelled or the account is anonymised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('deletion_receipt_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deletion_receipt_hash');
        });
    }
};
