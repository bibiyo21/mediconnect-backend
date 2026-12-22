<?php

use App\Modules\Notifications\Services\DeviceTokens;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * 6M-6 m-3: push registration on real parallel database sessions. These pass on the code before the review too: they pin the row lock
 * and the unique keys that were untested.
 */

beforeEach(function () {
    fresh_test_database();
    $this->seed(RbacSeeder::class);
});

afterEach(fn () => fresh_test_database());

/** @return array{string, string} user id and device id */
function race_phone(): array
{
    $user = patient_account();
    $device = (string) Str::uuid7();
    DB::table('user_devices')->insert(['id' => $device, 'user_id' => $user->id, 'platform' => 'ANDROID', 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    return [$user->id, $device];
}

it('leaves one row when two phones register one token at once', function () {
    [$a, $first] = race_phone();
    [$b, $second] = race_phone();

    $results = wi_race([
        fn () => app(DeviceTokens::class)->register($a, $first, 'FCM', 'fcm-token-shared'),
        fn () => app(DeviceTokens::class)->register($b, $second, 'FCM', 'fcm-token-shared'),
    ]);

    expect(array_column($results, 'ok'))->toBe([true, true])->and(DB::table('device_tokens')->count())->toBe(1);
});

it('stores nothing for a phone that is signing out while it registers', function () {
    [$user, $device] = race_phone();
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('user_devices')->where('id', $device)->update(['revoked_at' => now()]);

    $results = wi_race_with_parent([fn () => app(DeviceTokens::class)->register($user, $device, 'FCM', 'fcm-token-late')], function () use ($second) {
        usleep(500_000); // the registration is now waiting on the device row
        $second->commit();
    });

    expect($results[0]['ok'])->toBeFalse()->and($results[0]['elapsed'])->toBeGreaterThan(0.3)->and(DB::table('device_tokens')->count())->toBe(0);
});
