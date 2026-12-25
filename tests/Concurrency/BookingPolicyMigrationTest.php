<?php

use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Booking fees increment 2: the settings columns go and come back without touching a row's existing values. */

// A rollback by path only reaches the last batch, so each run starts from, and leaves, a database migrated in one.
beforeEach(fn () => fresh_test_database());

afterEach(fn () => fresh_test_database());

it('migrates the booking settings down and up, leaving the existing rows as they were', function () {
    $this->seed(SchedulingPolicySeeder::class);
    $path = 'database/migrations/2027_01_12_060000_add_booking_settings_to_scheduling_policies.php';
    $row = fn (): array => (array) DB::table('scheduling_policies')->sole();
    $columns = ['approval_mode', 'pay_at_clinic', 'desk_methods', 'cancellation_rule', 'reservation_fee_type', 'reservation_fee_amount', 'reservation_fee_basis_points',
        'reservation_fee_deductible', 'followup_rule', 'followup_basis_points', 'followup_applies_to', 'followup_scope', 'followup_window_days'];
    $before = array_diff_key($row(), array_flip($columns));

    Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);
    expect(Schema::hasColumns('scheduling_policies', ['approval_mode']))->toBeFalse()->and($row())->toBe($before);
    Artisan::call('migrate', ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);

    expect(Schema::hasColumns('scheduling_policies', $columns))->toBeTrue()
        ->and(array_diff_key($row(), array_flip($columns)))->toBe($before)
        ->and(array_filter(array_intersect_key($row(), array_flip($columns)), fn ($value) => $value !== null))->toBe([]);
});
