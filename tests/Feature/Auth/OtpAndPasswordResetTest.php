<?php

use App\Modules\Authentication\Services\OtpService;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    seed_roles();
    $this->messages = fake_messages();
});

function request_reset(string $email): string
{
    return test()->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertStatus(202)->json('data.challenge_id');
}

it('locks a challenge after five wrong codes, even if the right code comes next', function () {
    $user = account(Role::Patient);
    $challenge = request_reset($user->email);
    $code = $this->messages->lastCodeFor($user->email);
    $wrong = $code === '111111' ? '222222' : '111111';

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $wrong])->assertStatus(422);
    }

    $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $code])->assertStatus(422);
    expect(DB::table('otp_challenges')->where('public_id', $challenge)->value('status'))->toBe('FAILED')
        ->and(DB::table('security_events')->where('event_type', 'OTP_LOCKED')->exists())->toBeTrue();
});

it('expires codes after five minutes', function () {
    $user = account(Role::Patient);
    $challenge = request_reset($user->email);
    $code = $this->messages->lastCodeFor($user->email);

    $this->travel(6)->minutes();

    $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $code])->assertStatus(422);
});

it('never stores the code in the database and keeps only a keyed hash in the cache', function () {
    $user = account(Role::Patient);
    $challenge = request_reset($user->email);
    $code = $this->messages->lastCodeFor($user->email);

    expect(json_encode(DB::table('otp_challenges')->where('public_id', $challenge)->first()))->not->toContain($code)
        ->and(Cache::get('otp:'.$challenge))->toBeString()->not->toBe($code)->not->toContain($code);
});

it('answers forgot-password identically for unknown addresses and sends nothing', function () {
    $user = account(Role::Patient);

    $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);
    $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);

    expect([$unknown->status(), array_keys($unknown->json('data')), $unknown->json('message')])
        ->toBe([$known->status(), array_keys($known->json('data')), $known->json('message')])
        ->and($this->messages->lastCodeFor('nobody@example.com'))->toBeNull()
        ->and($this->messages->notices)->toBe([]);
});

it('limits codes per destination', function () {
    $user = account(Role::Patient);

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email], ['X-Forwarded-For' => "10.0.0.{$i}"])->assertStatus(202);
        $this->travel(15)->seconds(); // stay under the per-identifier minute limit
    }

    $this->travel(61)->seconds();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertStatus(429);
});

function guess_wrong(string $challenge, ?string $code, int $times, string $ip = '10.1.0.1'): void
{
    $wrong = $code === '111111' ? '222222' : '111111';

    foreach (range(1, $times) as $_) {
        test()->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $wrong])->assertStatus(422);
    }
}

it('cancels the earlier code when a new one is requested', function () {
    $user = account(Role::Patient);
    $first = request_reset($user->email);
    $firstCode = $this->messages->lastCodeFor($user->email);
    $second = request_reset($user->email);

    $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $first, 'code' => $firstCode])->assertStatus(422);
    $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $second, 'code' => $this->messages->lastCodeFor($user->email)])->assertOk();
});

it('caps wrong codes per destination across challenges and IPs, then recovers after the window', function () {
    config(['authentication.otp.per_destination_max_failures' => 6]);
    $user = account(Role::Patient);

    guess_wrong(request_reset($user->email), null, 5, '10.1.0.1');
    $challenge = request_reset($user->email);
    $code = $this->messages->lastCodeFor($user->email);
    guess_wrong($challenge, $code, 1, '10.1.0.2');

    // The sixth failure locks the destination: even the right code is refused, and no new code is sent.
    $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $code])
        ->assertStatus(429)->assertJson(['code' => 'RATE_LIMITED', 'message' => 'Too many attempts, try again later']);
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertStatus(429);
    expect($this->messages->notices)->toHaveCount(1);
    expect((int) DB::table('otp_challenges')->sum('attempts'))->toBe(6)
        ->and(DB::table('security_events')->where('event_type', 'OTP_LOCKED')->where('metadata->scope', 'destination')->count())->toBe(1);

    $this->travel(25)->hours();
    $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => request_reset($user->email), 'code' => $this->messages->lastCodeFor($user->email)])->assertOk();
});

it('locks an unknown address exactly like a known one', function () {
    config(['authentication.otp.per_destination_max_failures' => 3]);
    $user = account(Role::Patient);

    $run = function (string $email, string $ip) {
        $challenge = request_reset($email);
        guess_wrong($challenge, $this->messages->lastCodeFor($email), 3, $ip);
        $verify = $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => '333333']);
        $again = $this->postJson('/api/v1/auth/forgot-password', ['email' => $email]);

        $notices = array_values(array_filter($this->messages->notices, fn (array $n) => $n['destination'] === $email));

        return [$verify->status(), $verify->json('message'), $verify->json('errors'), $again->status(), $again->json('message'), array_column($notices, 'notice')];
    };

    $unknown = $run('nobody@example.com', '10.2.0.1');
    expect($unknown)->toBe($run($user->email, '10.2.0.2'))
        ->and($unknown[0])->toBe(429)
        ->and($unknown[5])->toBe([OtpService::lockNotice(60)]);
});

/** Two wrong codes trip a lock (one guess on each of two fresh codes). Time moves on a little so the per-address limits stay out of the way. */
function trip_lock(string $email): void
{
    foreach ([1, 2] as $_) {
        guess_wrong(request_reset($email), null, 1);
        test()->travel(61)->seconds();
    }
}

function lock_state(): object
{
    return DB::table('otp_destination_locks')->first();
}

it('raises the lock 1 h, 6 h, 24 h, then keeps 24 h, with one notice per lock naming the pause', function () {
    config(['authentication.otp.per_destination_max_failures' => 2]);
    $email = 'nobody@example.com';

    foreach ([[60, 'about 1 hour.'], [360, 'about 6 hours.'], [1440, 'about 24 hours.'], [1440, 'about 24 hours.']] as $i => [$minutes, $words]) {
        trip_lock($email);

        expect(lock_state()->strikes)->toBe($i + 1)
            ->and($this->messages->notices)->toHaveCount($i + 1)
            ->and(end($this->messages->notices)['notice'])->toBe(OtpService::lockNotice($minutes))->toContain($words);

        // Still locked a minute before the end (429, nothing new sent, no second notice), open a minute after.
        $this->travel($minutes - 3)->minutes();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertStatus(429);
        $this->travel(4)->minutes();
        request_reset($email);
        $this->travel(6)->minutes();
    }

    expect(DB::table('security_events')->where('event_type', 'OTP_LOCKED')->where('metadata->scope', 'destination')->count())->toBe(4)
        ->and(DB::table('otp_destination_locks')->count())->toBe(1);
});

it('starts the count again after a lock, so the next lock needs a fresh set of wrong codes', function () {
    config(['authentication.otp.per_destination_max_failures' => 2]);
    $email = 'nobody@example.com';
    trip_lock($email);
    $this->travel(2)->hours();

    guess_wrong(request_reset($email), null, 1); // one failure: the two before the lock no longer count
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertStatus(202);

    expect(lock_state()->strikes)->toBe(1)->and($this->messages->notices)->toHaveCount(1);
});

it('goes back to the first lock after a quiet period, and escalates just inside the memory window', function () {
    config(['authentication.otp.per_destination_max_failures' => 2]);
    $email = 'nobody@example.com';
    trip_lock($email);
    $this->travel(60 + 6 * 24 * 60)->minutes(); // second lock, 6 days after the first ended: inside 7 days
    trip_lock($email);
    expect(lock_state()->strikes)->toBe(2);

    $this->travel(360 + 8 * 24 * 60)->minutes(); // quiet for longer than the window
    trip_lock($email);

    expect(lock_state()->strikes)->toBe(1)
        ->and(end($this->messages->notices)['notice'])->toBe(OtpService::lockNotice(60));
});

it('takes the three lengths and the memory window from config', function () {
    config(['authentication.otp.per_destination_max_failures' => 2, 'authentication.otp.lock_minutes' => [10, 20, 30], 'authentication.otp.lock_memory_days' => 1]);
    $email = 'nobody@example.com';
    trip_lock($email);
    expect(DB::table('otp_destination_locks')->selectRaw('extract(epoch from locked_until - locked_at) / 60 as m')->value('m'))->toEqual(10);

    $this->travel(15)->minutes();
    trip_lock($email);
    expect(DB::table('otp_destination_locks')->selectRaw('extract(epoch from locked_until - locked_at) / 60 as m')->value('m'))->toEqual(20);

    $this->travel(30 + 2 * 24 * 60)->minutes();
    trip_lock($email);
    expect(lock_state()->strikes)->toBe(1);
});

it('fails closed when the lock lengths are 0, negative or empty', function (array $steps, int $expected) {
    config(['authentication.otp.per_destination_max_failures' => 2, 'authentication.otp.lock_minutes' => $steps]);
    trip_lock('nobody@example.com');

    expect(DB::table('otp_destination_locks')->selectRaw('extract(epoch from locked_until - locked_at) / 60 as m')->value('m'))->toEqual($expected)
        ->and(lock_state()->strikes)->toBe(1)
        ->and($this->messages->notices)->toHaveCount(1);
})->with([
    'zero' => [[0], 5],
    'negative' => [[-30, -1], 5],
    'empty list' => [[], 1440],
    'non-numeric' => [['', null], 1440],
]);

it('still locks and answers 429 when the notice cannot be sent', function () {
    config(['authentication.otp.per_destination_max_failures' => 2]);
    $email = 'nobody@example.com';
    $this->messages->failNotices = true;

    Log::spy();
    trip_lock($email);

    expect(lock_state()->strikes)->toBe(1)->and($this->messages->notices)->toBe([]);
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertStatus(429);
    // The failure is logged by class only: the exception message could carry the address.
    Log::shouldHaveReceived('warning')->with('otp.lock_notice_failed', ['channel' => 'EMAIL', 'exception' => RuntimeException::class])->atLeast()->once();
});

it('escalates a known address exactly like an unknown one', function () {
    config(['authentication.otp.per_destination_max_failures' => 2]);
    $user = account(Role::Patient);

    $run = function (string $email) {
        trip_lock($email);
        $this->travel(61)->minutes();
        trip_lock($email);
        $locked = $this->postJson('/api/v1/auth/forgot-password', ['email' => $email]);
        $notices = array_column(array_filter($this->messages->notices, fn (array $n) => $n['destination'] === $email), 'notice');
        $row = lock_state();
        DB::table('otp_destination_locks')->delete();
        $this->travelBack();

        return [$locked->status(), $locked->json('message'), $row->strikes, array_values($notices)];
    };

    $known = $run($user->email);

    expect($known)->toBe($run('nobody@example.com'))
        ->and($known[3])->toBe([OtpService::lockNotice(60), OtpService::lockNotice(360)]);
});

it('ends a signed-in web session when the password is reset', function () {
    $user = account(Role::Patient);
    $this->withHeader('Origin', WEB_ORIGIN)->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => TEST_PASSWORD])->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();

    $challenge = request_reset($user->email);
    $token = $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $this->messages->lastCodeFor($user->email)])->json('data.verification_token');
    $this->postJson('/api/v1/auth/reset-password', [
        'email' => $user->email, 'verification_token' => $token,
        'password' => 'Brand-new-pass-77', 'password_confirmation' => 'Brand-new-pass-77',
    ])->assertOk();
    app('auth')->forgetGuards();

    $this->getJson('/api/v1/auth/me')->assertStatus(401);
});

it('resets the password with a verified code and signs out every device', function () {
    $user = account(Role::Patient);
    $phone = native_login($user)->json('data.tokens');

    $challenge = request_reset($user->email);
    $token = $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $this->messages->lastCodeFor($user->email)])
        ->assertOk()->json('data.verification_token');

    $this->postJson('/api/v1/auth/reset-password', [
        'email' => $user->email,
        'verification_token' => $token,
        'password' => 'Brand-new-pass-77',
        'password_confirmation' => 'Brand-new-pass-77',
    ])->assertOk();
    app('auth')->forgetGuards();

    expect(Hash::check('Brand-new-pass-77', User::find($user->id)->password))->toBeTrue()
        ->and(DB::table('security_events')->where('event_type', 'PASSWORD_RESET')->exists())->toBeTrue();

    $this->getJson('/api/v1/auth/me', bearer($phone['access_token']))->assertStatus(401);
    $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $phone['refresh_token']])->assertStatus(401);

    // The verification token is single-use.
    $this->postJson('/api/v1/auth/reset-password', [
        'email' => $user->email, 'verification_token' => $token,
        'password' => 'Another-pass-88', 'password_confirmation' => 'Another-pass-88',
    ])->assertStatus(422);
});

it('verifies the signed-in user\'s own mobile number', function () {
    $user = account(Role::Patient);
    $user->forceFill(['mobile_e164' => '+639181112222', 'mobile_verified_at' => null])->save();
    $access = native_login($user)->json('data.tokens.access_token');

    $challenge = $this->postJson('/api/v1/auth/otp', ['purpose' => 'VERIFY_MOBILE'], bearer($access))->assertStatus(202)->json('data.challenge_id');
    $token = $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $this->messages->lastCodeFor('+639181112222')])->json('data.verification_token');

    $this->postJson('/api/v1/auth/verify-mobile', ['verification_token' => $token], bearer($access))->assertOk();

    expect($user->refresh()->mobile_verified_at)->not->toBeNull();
});

/** A signed-in patient with an unverified email address. @return array{0: User, 1: string} */
function unverified_email_account(): array
{
    $user = account(Role::Patient);
    $user->forceFill(['email_verified_at' => null])->save();

    return [$user, native_login($user)->json('data.tokens.access_token')];
}

/** A verification token from the public or signed-in OTP routes. */
function email_token(string $purpose, string $email, string $access): string
{
    app('auth')->forgetGuards();
    $challenge = test()->postJson('/api/v1/auth/otp', ['purpose' => $purpose], bearer($access))->assertStatus(202)->json('data.challenge_id');

    return test()->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => test()->messages->lastCodeFor($email)])->assertOk()->json('data.verification_token');
}

function verify_email(string $token, string $access): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/verify-email', ['verification_token' => $token], bearer($access));
}

it('verifies the signed-in user\'s own email address once (T2)', function () {
    [$user, $access] = unverified_email_account();
    $token = email_token('VERIFY_EMAIL', $user->email, $access);

    verify_email($token, $access)->assertOk();
    expect($user->refresh()->email_verified_at)->not->toBeNull();

    $user->forceFill(['email_verified_at' => null])->save();
    verify_email($token, $access)->assertStatus(422);
    expect($user->refresh()->email_verified_at)->toBeNull();
});

it('does not verify an email address with a token for another purpose (T2)', function () {
    [$user, $access] = unverified_email_account();
    $token = request_reset($user->email);
    $token = $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $token, 'code' => $this->messages->lastCodeFor($user->email)])->assertOk()->json('data.verification_token');

    verify_email($token, $access)->assertStatus(422);
    expect($user->refresh()->email_verified_at)->toBeNull();
});

it('does not verify an email address with another account\'s token (T2)', function () {
    [$owner, $ownerAccess] = unverified_email_account();
    [$user, $access] = unverified_email_account();
    $token = email_token('VERIFY_EMAIL', $owner->email, $ownerAccess);

    verify_email($token, $access)->assertStatus(422);

    // The same address moved to another account: the token still belongs to the account that asked for it.
    $address = $owner->email;
    $owner->forceFill(['email' => 'moved-'.$address])->save();
    $user->forceFill(['email' => $address])->save();
    verify_email($token, $access)->assertStatus(422);

    expect($user->refresh()->email_verified_at)->toBeNull()->and($owner->refresh()->email_verified_at)->toBeNull();
});

it('does not verify an email address with an expired token (T2)', function () {
    [$user, $access] = unverified_email_account();
    $token = email_token('VERIFY_EMAIL', $user->email, $access);

    $this->travel((int) config('authentication.otp.verification_token_minutes') + 1)->minutes();

    verify_email($token, $access)->assertStatus(422);
    expect($user->refresh()->email_verified_at)->toBeNull();
});
