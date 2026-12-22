<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The fingerprint of the organization the reviewer approved; apply refuses when it moved (§12.2).
        Schema::table('hmo_import_records', fn (Blueprint $table) => $table->char('reviewed_version', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('hmo_import_records', fn (Blueprint $table) => $table->dropColumn('reviewed_version'));
    }
};
