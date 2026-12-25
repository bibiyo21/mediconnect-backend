<?php

use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/* Booking fees increment 5: the terms table and the clinic hours column go and come back; rows that exist keep their values. */

// A rollback by path only reaches the last batch, so each run starts from, and leaves, a database migrated in one.
beforeEach(fn () => fresh_test_database());

afterEach(fn () => fresh_test_database());

it('migrates down and up, leaving the existing policy rows as they were', function () {
    $this->seed(SchedulingPolicySeeder::class);
    // A row that only an earlier switched-on period can leave: the rollback has to drop its rule with its hours.
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => (string) Str::uuid7(),
        'effective_from' => '2027-01-01 00:00:00+00', 'cancellation_rule' => 'DEADLINE', 'booking_cancellation_hours' => 72]);
    $platform = fn (): array => array_diff_key((array) DB::table('scheduling_policies')->where('scope_type', 'PLATFORM')->sole(), ['booking_cancellation_hours' => null]);
    $before = $platform();
    $run = function (string $command, string $file): void {
        Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => "database/migrations/{$file}.php", '--force' => true]);
    };
    $hours = '2027_01_14_060000_add_booking_cancellation_hours_to_scheduling_policies';
    $terms = '2027_01_14_060100_create_appointment_terms';

    $run('migrate:rollback', $terms);
    $run('migrate:rollback', $hours);
    expect(Schema::hasTable('appointment_terms'))->toBeFalse()
        ->and(Schema::hasColumn('scheduling_policies', 'booking_cancellation_hours'))->toBeFalse()
        ->and($platform())->toBe($before)
        ->and(DB::table('scheduling_policies')->where('scope_type', 'CLINIC_LOCATION')->value('cancellation_rule'))->toBeNull();
    $run('migrate', $hours);
    $run('migrate', $terms);

    expect(Schema::hasTable('appointment_terms'))->toBeTrue()
        ->and(Schema::hasColumn('scheduling_policies', 'booking_cancellation_hours'))->toBeTrue()
        ->and($platform())->toBe($before)
        ->and(DB::table('scheduling_policies')->whereNotNull('booking_cancellation_hours')->count())->toBe(0);
});
