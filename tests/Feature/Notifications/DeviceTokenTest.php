<?php

use App\Modules\Authentication\Contracts\RevokesSessions;
use App\Modules\Notifications\Contracts\PushGateway;
use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Notifications\Jobs\SendPushNotification;
use App\Modules\Notifications\Push\FakePushGateway;
use App\Modules\Notifications\Push\PushConfigGuard;
use App\Modules\Payouts\Services\PayoutNotices;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * 6M-6: a push token belongs to the signed-in phone. It goes when the sign-in goes, and the sender only reaches phones
 * that are still signed in. The provider is a FAKE: nothing leaves the machine.
 */

beforeEach(function () {
    seed_roles();
    fake_messages();
    Queue::fake();
    config(['services.push.driver' => 'fake']);
    app()->forgetInstance(PushGateway::class);
    $this->patient = patient_account();
    $this->login = native_login($this->patient)->json('data');
    $this->headers = bearer($this->login['tokens']['access_token']);
});

function register_push(array $headers, string $token = 'fcm-token-aaaa', string $provider = 'FCM')
{
    return test()->postJson('/api/v1/notifications/device-tokens', ['provider' => $provider, 'token' => $token], $headers);
}

function push_to(User $user): FakePushGateway
{
    $id = app(SendsNotifications::class)->notify($user->id, 'walkins.cancelled', 'Your walk-in queue entry was cancelled', 'Open the app for details.');
    $gateway = app(PushGateway::class);
    (new SendPushNotification($id))->handle($gateway);

    return $gateway;
}

/** @return list<string> */
function stored_tokens(): array
{
    return DB::table('device_tokens')->orderBy('token')->pluck('token')->all();
}

it('registers, repeats and replaces the token of this phone, never returning it', function () {
    register_push($this->headers)->assertOk();
    $again = register_push($this->headers)->assertOk();
    expect($again->getContent())->not->toContain('fcm-token-aaaa');
    expect(stored_tokens())->toBe(['fcm-token-aaaa']);

    register_push($this->headers, 'fcm-token-bbbb')->assertOk();
    expect(stored_tokens())->toBe(['fcm-token-bbbb'])
        ->and(DB::table('device_tokens')->value('user_device_id'))->toBe($this->login['device_id']);

    expect(push_to($this->patient)->sent)->toHaveCount(1);
    expect(DB::table('notification_deliveries')->where('channel', 'PUSH')->value('status'))->toBe('SENT');
});

it('removes the token, idempotently', function () {
    register_push($this->headers)->assertOk();

    $this->deleteJson('/api/v1/notifications/device-tokens', [], $this->headers)->assertOk();
    $this->deleteJson('/api/v1/notifications/device-tokens', [], $this->headers)->assertOk();

    expect(stored_tokens())->toBe([]);
});

it('validates the provider and the token', function (array $body) {
    $this->postJson('/api/v1/notifications/device-tokens', $body, $this->headers)->assertStatus(422);
})->with([
    'no provider' => [['token' => 'fcm-token-aaaa']],
    'unknown provider' => [['provider' => 'SMS', 'token' => 'fcm-token-aaaa']],
    'short' => [['provider' => 'FCM', 'token' => 'abc']],
    'spaces' => [['provider' => 'FCM', 'token' => 'fcm token aaaa']],
    'long' => [['provider' => 'FCM', 'token' => str_repeat('a', 513)]],
]);

it('refuses a browser session', function () {
    fresh_session();
    $this->withHeaders(['Origin' => WEB_ORIGIN])->postJson('/api/v1/auth/login', ['identifier' => $this->patient->email, 'password' => TEST_PASSWORD])->assertOk();

    register_push(['Origin' => WEB_ORIGIN])->assertStatus(422);
    expect(stored_tokens())->toBe([]);
});

it('moves a token to the account that registers it on the same phone', function () {
    register_push($this->headers)->assertOk();
    $next = patient_account();
    fresh_session();

    register_push(signed_in($next))->assertOk();

    expect(DB::table('device_tokens')->count())->toBe(1);
    expect(push_to($this->patient)->sent)->toBe([]);
    expect(push_to($next)->sent)->toHaveCount(1);
});

it('drops the token when the sign-in ends', function (string $how) {
    register_push($this->headers)->assertOk();

    match ($how) {
        'logout' => $this->postJson('/api/v1/auth/logout', [], $this->headers)->assertOk(),
        'device removed' => $this->deleteJson('/api/v1/auth/devices/'.$this->login['device_id'], [], $this->headers)->assertOk(),
        'everything ended' => app(RevokesSessions::class)->revokeEverything($this->patient),
        'deletion requested' => $this->postJson('/api/v1/auth/account/deletion-request', ['current_password' => TEST_PASSWORD], $this->headers)->assertStatus(202),
    };

    expect(stored_tokens())->toBe([]);
})->with(['logout', 'device removed', 'everything ended', 'deletion requested']);

it('sends nothing to a phone whose sign-in ran out', function () {
    register_push($this->headers)->assertOk();
    DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
    DB::table('auth_refresh_tokens')->update(['expires_at' => now()->subMinute()]);

    expect(push_to($this->patient)->sent)->toBe([]);
    expect(DB::table('notification_deliveries')->where('channel', 'PUSH')->value('status'))->toBe('SKIPPED');
});

it('removes a token the provider reports dead', function () {
    register_push($this->headers, 'dead-token-aaaa')->assertOk();

    expect(push_to($this->patient)->sent)->toBe([])->and(stored_tokens())->toBe([]);
    expect(DB::table('notification_deliveries')->where('channel', 'PUSH')->value('error'))->toContain('rejected every token');
});

it('refuses the local push drivers everywhere but local and testing', function (string $environment) {
    foreach (['log', 'fake'] as $driver) {
        expect(fn () => PushConfigGuard::assertSafe($environment, $driver))->toThrow(RuntimeException::class);
    }
    PushConfigGuard::assertSafe($environment, 'disabled');
})->with(['production', 'PRODUCTION', 'prod', 'staging']);

it('sends nothing to the phone of a suspended account whose sessions were not ended', function () {
    register_push($this->headers)->assertOk();
    DB::table('users')->where('id', $this->patient->id)->update(['status' => 'SUSPENDED']);

    expect(push_to($this->patient)->sent)->toBe([]);
    expect(DB::table('notification_deliveries')->where('channel', 'PUSH')->value('status'))->toBe('SKIPPED');
});

it('sends nothing to a phone that has not been used for a week, until it registers again', function () {
    register_push($this->headers)->assertOk();
    DB::table('user_devices')->update(['last_seen_at' => now()->subDays(8)]);
    DB::table('device_tokens')->update(['last_registered_at' => now()->subDays(8)]);

    expect(push_to($this->patient)->sent)->toBe([])->and(stored_tokens())->toHaveCount(1);

    register_push($this->headers)->assertOk();
    expect(push_to($this->patient)->sent)->toHaveCount(1);
});

it('purges the token of a phone that is no longer signed in, and keeps a live one', function () {
    register_push($this->headers)->assertOk();
    $this->artisan('notifications:purge')->assertSuccessful();
    expect(stored_tokens())->toHaveCount(1);

    DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
    DB::table('auth_refresh_tokens')->update(['expires_at' => now()->subMinute()]);
    $this->artisan('notifications:purge')->assertSuccessful();

    expect(stored_tokens())->toBe([]);
});

it('limits how often a token is registered', function () {
    foreach (range(1, 20) as $_) {
        register_push($this->headers)->assertOk();
    }

    register_push($this->headers)->assertStatus(429);
});

it('still pushes a payout account notice to a phone that was not opened for a week (review 6P-1 s-2)', function () {
    register_push($this->headers)->assertOk();
    DB::table('user_devices')->update(['last_seen_at' => now()->subDays(8)]);
    DB::table('device_tokens')->update(['last_registered_at' => now()->subDays(8)]);
    $fake = app(PushGateway::class);
    $doctor = (string) Str::uuid7();
    DB::table('doctor_profiles')->insert(['id' => $doctor, 'user_id' => $this->patient->id, 'display_name' => 'Dr. Synthetic', 'created_at' => now(), 'updated_at' => now()]);

    app(PayoutNotices::class)->accountChanged($doctor, (string) Str::uuid7(), '1234');
    (new SendPushNotification((string) DB::table('notifications')->value('id')))->handle($fake);

    expect($fake->sent)->toHaveCount(1);
});
