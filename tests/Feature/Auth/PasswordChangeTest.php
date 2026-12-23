<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/* 6P-2: a signed-in change of password, and asking after a lost account-deletion answer (review 6W-7 m-2). */

beforeEach(function () {
    seed_roles();
    $this->messages = fake_messages();
    $this->patient = patient_account();
});

function new_password(string $current, string $new = 'Another-pass-2027'): array
{
    return ['current_password' => $current, 'password' => $new, 'password_confirmation' => $new];
}

it('changes the password, keeps this sign-in and ends every other one, with an event and a notice', function (string $how) {
    $other = native_login($this->patient)->json('data.tokens');
    $headers = $how === 'bearer' ? bearer(native_login($this->patient)->json('data.tokens.access_token')) : session_for($this->patient);
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/auth/change-password', new_password(TEST_PASSWORD), $headers)->assertOk();

    expect(Hash::check('Another-pass-2027', $this->patient->fresh()->password))->toBeTrue()
        ->and(DB::table('security_events')->where('event_type', 'PASSWORD_CHANGED')->count())->toBe(1);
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
