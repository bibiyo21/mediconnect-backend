<?php

use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Booking fees increment 11: the waiver table and the proof column go and come back; accepted terms that exist keep their values. */

// A rollback by path only reaches the last batch, so each run starts from, and leaves, a database migrated in one.
beforeEach(fn () => fresh_test_database());

afterEach(fn () => fresh_test_database());

it('migrates down and up, leaving the existing terms as they were', function () {
    seed_roles();
    $this->seed(SchedulingPolicySeeder::class);
    $file = '2027_01_17_060000_record_follow_up_waivers';
    $run = function (string $command, ?string $migration = null) use ($file): void {
        Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => 'database/migrations/'.($migration ?? $file).'.php', '--force' => true]);
    };
    // Increment 10 added columns after this one's: it goes down first and comes back last, so the columns keep their order.
    $later = '2027_01_27_060000_add_refund_terms_to_appointment_terms';
    $columns = fn (): array => Schema::getColumnListing('appointment_terms');
    $with = $columns();

    $run('migrate:rollback', $later);
    $columnsBefore = $columns();
    $run('migrate:rollback');
    expect(Schema::hasTable('reservation_fee_waivers'))->toBeFalse()->and($columns())->toBe(array_values(array_diff($columnsBefore, ['followup_proof_appointment_id'])))
        ->and(DB::table('scheduling_policies')->where('scope_type', 'PLATFORM')->count())->toBe(1);
    $run('migrate');
    $run('migrate', $later);

    expect(Schema::hasTable('reservation_fee_waivers'))->toBeTrue()->and($columns())->toBe($with);
});
