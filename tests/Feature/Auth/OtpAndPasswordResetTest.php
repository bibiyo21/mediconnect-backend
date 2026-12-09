<?php

use App\Modules\Authentication\Services\OtpService;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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
        ->and($unknown[5])->toBe([OtpService::LOCK_NOTICE]);
});

it('sends no second lock notice when the rolling cap is reached again inside the window', function () {
    config(['authentication.otp.per_destination_max_failures' => 2]);
    $email = 'nobody@example.com';

    guess_wrong(request_reset($email), null, 1);
    $this->travel(23)->hours();
    guess_wrong(request_reset($email), null, 1);
    expect($this->messages->notices)->toHaveCount(1);

    $this->travel(61)->minutes(); // the first failure has aged out, the notice window has not
    guess_wrong(request_reset($email), null, 1);

    expect($this->messages->notices)->toHaveCount(1)
        ->and(DB::table('security_events')->where('event_type', 'OTP_LOCKED')->count())->toBe(2);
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
