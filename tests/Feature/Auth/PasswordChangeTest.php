<?php

use App\Modules\Authentication\Actions\ChangePassword;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/* 6P-2: a signed-in change of password, and asking after a lost account-deletion answer (review 6W-7 m-2). */

beforeEach(function () {
    seed_roles();
    $this->messages = fake_messages();
    $this->patient = patient_account();
    $this->patient->forceFill(['mobile_e164' => '+639171234567', 'mobile_verified_at' => now()])->save();
});

function new_password(string $current, string $new = 'Another-pass-2027'): array
{
    return ['current_password' => $current, 'password' => $new, 'password_confirmation' => $new];
}

it('changes the password, keeps this sign-in and ends every other one, with an event and a notice', function (string $how) {
    $other = native_login($this->patient)->json('data.tokens');
    $headers = $how === 'bearer' ? bearer(native_login($this->patient)->json('data.tokens.access_token')) : cookie_session($this->patient);
    app('auth')->forgetGuards();
    $sessionId = session()->getId();

    $this->postJson('/api/v1/auth/change-password', new_password(TEST_PASSWORD), $headers)->assertOk();

    expect(Hash::check('Another-pass-2027', $this->patient->fresh()->password))->toBeTrue()
        ->and(DB::table('security_events')->where('event_type', 'PASSWORD_CHANGED')->count())->toBe(1);
    if ($how === 'cookie') {
        // A new session id, and the browser that made the change stays signed in.
        expect(session()->getId())->not->toBe($sessionId);
    }
    $sent = collect($this->messages->notices)->filter(fn (array $n) => str_contains($n['notice'], 'password was changed'))->pluck('destination');
    expect($sent->all())->toEqualCanonicalizing([$this->patient->email, $this->patient->mobile_e164]);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', $headers)->assertOk();
    fresh_session();
    $this->getJson('/api/v1/auth/me', bearer($other['access_token']))->assertUnauthorized();
    $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $other['refresh_token']])->assertUnauthorized();
})->with(['bearer', 'cookie']);

it('refuses a wrong current password, a weak or repeated new one, and nobody signed in', function (array $body, string $field) {
    $headers = session_for($this->patient);

    $this->postJson('/api/v1/auth/change-password', $body, $headers)->assertStatus(422)->assertJsonValidationErrorFor($field, 'errors');

    expect(Hash::check(TEST_PASSWORD, $this->patient->fresh()->password))->toBeTrue();
})->with([
    'wrong current' => [fn () => new_password('not-it-at-all-1'), 'current_password'],
    'weak' => [fn () => new_password(TEST_PASSWORD, 'short'), 'password'],
    'same' => [fn () => new_password(TEST_PASSWORD, TEST_PASSWORD), 'password'],
]);

it('needs a sign-in', function () {
    $this->postJson('/api/v1/auth/change-password', new_password(TEST_PASSWORD))->assertUnauthorized();
});

it('limits guesses per account, also when the body names a new identifier each time', function () {
    $headers = session_for($this->patient);
    $last = null;
    foreach (range(1, 6) as $i) {
        $last = $this->postJson('/api/v1/auth/change-password', [...new_password('wrong-guess-'.$i), 'identifier' => "x{$i}@example.test"], $headers);
    }

    $last->assertStatus(429);
});

it('tells the holder of the receipt that the deletion was received, without cancelling it', function () {
    $receipt = (string) Str::uuid();
    $headers = session_for($this->patient);
    $this->postJson('/api/v1/auth/account/deletion-request', ['current_password' => TEST_PASSWORD, 'receipt' => $receipt], $headers)->assertStatus(202);
    fresh_session();

    $answer = $this->postJson('/api/v1/auth/account/deletion-status', ['receipt' => strtoupper($receipt)])->assertOk()->assertJsonPath('data.received', true);
    expect($answer->json('data.deletion_scheduled_for'))->not->toBeNull()
        ->and(DB::table('users')->where('id', $this->patient->id)->value('deletion_requested_at'))->not->toBeNull()
        ->and(DB::table('users')->where('id', $this->patient->id)->value('deletion_receipt_hash'))->not->toBe($receipt);
    $this->postJson('/api/v1/auth/account/deletion-status', ['receipt' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.received', false);

    // Signing in cancels, as before, and the receipt stops answering.
    native_login($this->patient)->assertOk();
    $this->postJson('/api/v1/auth/account/deletion-status', ['receipt' => $receipt])->assertJsonPath('data.received', false);
});

it('refuses a receipt that is not a UUID', function () {
    $this->postJson('/api/v1/auth/account/deletion-status', ['receipt' => 'guess'])->assertStatus(422);
});

/* Review 6P-2 s-2: what was opened before a password change stops working. */

it('voids a reset code and a reset proof opened before the change', function (bool $verified) {
    $challenge = $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->patient->email])->assertStatus(202)->json('data.challenge_id');
    $code = $this->messages->lastCodeFor($this->patient->email);
    $token = $verified ? $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('data.verification_token') : null;
    $headers = session_for($this->patient);
    $this->postJson('/api/v1/auth/change-password', new_password(TEST_PASSWORD), $headers)->assertOk();
    fresh_session();

    if ($token === null) {
        $this->postJson('/api/v1/auth/otp/verify', ['challenge_id' => $challenge, 'code' => $code])->assertStatus(422);
    } else {
        $this->postJson('/api/v1/auth/reset-password', ['email' => $this->patient->email, 'verification_token' => $token,
            'password' => 'Attacker-pass-2027', 'password_confirmation' => 'Attacker-pass-2027'])->assertStatus(422);
    }
    expect(Hash::check('Another-pass-2027', $this->patient->fresh()->password))->toBeTrue();
})->with(['code' => false, 'proof' => true]);

it('refuses to finish a sign-in that used the old password and waits for the authenticator', function () {
    $admin = account(Role::Admin);
    [$secret, , $access] = enroll_mfa($admin);
    $waiting = native_login($admin)->json('data.mfa_challenge_id');
    fresh_session();
    $this->postJson('/api/v1/auth/change-password', new_password(TEST_PASSWORD), bearer($access))->assertOk();
    fresh_session();
    $devices = DB::table('user_devices')->where('user_id', $admin->id)->count();
    $this->travel(31)->seconds();

    $this->postJson('/api/v1/auth/mfa/verify', ['mfa_challenge_id' => $waiting, 'code' => current_totp($secret)])->assertStatus(422);

    expect(DB::table('user_devices')->where('user_id', $admin->id)->count())->toBe($devices);
});

it('refuses a sign-in whose password changed between the check and the session', function () {
    $changed = false;
    // The second-factor lookup runs after the password check and before the sign-in.
    DB::listen(function ($query) use (&$changed) {
        if (! $changed && str_contains($query->sql, 'mfa')) {
            $changed = true;
            DB::table('users')->where('id', $this->patient->id)->update(['password' => Hash::make('Another-pass-2027')]);
        }
    });

    native_login($this->patient)->assertStatus(401);

    expect($changed)->toBeTrue()->and(DB::table('user_devices')->where('user_id', $this->patient->id)->count())->toBe(0);
});

it('leaves a security event for a wrong current password, wherever it is asked (review 6P-2 s-3)', function (string $method, string $uri, array $body) {
    $headers = session_for($this->patient);

    $this->json($method, $uri, [...$body, 'current_password' => 'not-it-at-all-1'], $headers)->assertStatus(422)->assertJsonValidationErrorFor('current_password', 'errors');

    expect(DB::table('security_events')->where('event_type', 'PASSWORD_CHECK_FAILED')->where('user_id', $this->patient->id)->value('severity'))->toBe('WARNING');
})->with([
    'change password' => ['POST', '/api/v1/auth/change-password', ['password' => 'Another-pass-2027', 'password_confirmation' => 'Another-pass-2027']],
    'account deletion' => ['POST', '/api/v1/auth/account/deletion-request', []],
    'contact change' => ['POST', '/api/v1/auth/contact/otp', ['email' => 'new@example.test']],
]);

it('accepts only a random (version 4) receipt (review 6P-2 n-4)', function (string $receipt) {
    $this->postJson('/api/v1/auth/account/deletion-status', ['receipt' => $receipt])->assertStatus(422);
})->with(['00000000-0000-0000-0000-000000000000', '019f0000-0000-7000-8000-000000000000']);

it('records the wrong guess of the slower of two password changes', function () {
    $user = patient_account();
    $stale = User::findOrFail($user->id); // read before the other change committed
    DB::table('users')->where('id', $user->id)->update(['password' => Hash::make('Another-Pass-9911!')]);

    expect(fn () => app(ChangePassword::class)->handle($stale, TEST_PASSWORD, 'Third-Pass-7788!', null))->toThrow(ValidationException::class)
        ->and(DB::table('security_events')->where('user_id', $user->id)->where('event_type', 'PASSWORD_CHECK_FAILED')->count())->toBe(1);
});
