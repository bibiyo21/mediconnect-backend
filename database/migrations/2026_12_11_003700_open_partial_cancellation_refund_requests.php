<?php

use App\Modules\Appointments\Contracts\CancellationRefunds;
use Illuminate\Database\Migrations\Migration;

/**
 * Data only (owner 2026-12-09): partial cancellation entitlements recorded earlier opened nothing; open their REQUESTED row now. No money
 * moves. Safe to repeat.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(CancellationRefunds::class)->openMissing();
    }

    public function down(): void
    {
        // The requests may already be decided; they stay.
    }
};
