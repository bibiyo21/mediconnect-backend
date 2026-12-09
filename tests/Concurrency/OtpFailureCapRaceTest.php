<?php

use App\Modules\Authentication\Enums\OtpPurpose;
use App\Modules\Authentication\Exceptions\AuthFailure;
use App\Modules\Authentication\Services\Destination;
use App\Modules\Authentication\Services\OtpService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Parallel guesses against one destination, on different codes (so different
 * rows), must not pass the destination cap, and parallel requests for a code
 * must leave only one usable.
 */

beforeEach(function () {
    config(['database.connections.pgsql_second' => config('database.connections.pgsql'), 'authentication.otp.per_destination_max_failures' => 3]);
    fresh_test_database();
    fake_messages();
    $this->destination = Destination::email('race@example.com');
});

afterEach(fn () => fresh_test_database());

function otp_challenge_for(OtpPurpose $purpose): string
{
    return app(OtpService::class)->issue($purpose, test()->destination, null, deliverCode: false)->public_id;
}

it('counts no more wrong codes than the cap when guesses arrive together', function () {
    $challenges = array_map(otp_challenge_for(...), [OtpPurpose::ResetPassword, OtpPurpose::Register, OtpPurpose::ChangeEmail]);

    $jobs = array_map(fn (string $id) => fn () => app(OtpService::class)->verify($id, '111111'), [...$challenges, ...$challenges, ...$challenges]);

    expect(wi_outcomes(wi_race($jobs)))->toBe(array_fill(0, 9, AuthFailure::class))
        ->and((int) DB::table('otp_challenges')->sum('attempts'))->toBe(3)
        ->and(DB::table('security_events')->where('event_type', 'OTP_LOCKED')->count())->toBe(1)
        ->and(DB::table('otp_destination_locks')->count())->toBe(1)
        ->and((int) DB::table('otp_destination_locks')->value('strikes'))->toBe(1);
});

it('makes a guess wait while another session holds the destination', function () {
    $challenge = otp_challenge_for(OtpPurpose::ResetPassword);
    $other = DB::connection('pgsql_second');
    $other->beginTransaction();
    $other->select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [OtpService::DESTINATION_LOCK, $this->destination->hash()]);

    DB::statement("SET lock_timeout = '300ms'");
    expect(fn () => app(OtpService::class)->verify($challenge, '111111'))->toThrow(QueryException::class, 'lock timeout');
    DB::statement('RESET lock_timeout');
    $other->rollBack();
});

it('leaves one pending code when several are requested together', function () {
    $job = fn () => otp_challenge_for(OtpPurpose::ResetPassword);

    expect(wi_outcomes(wi_race([$job, $job, $job, $job])))->toBe(array_fill(0, 4, 'ok'))
        ->and(DB::table('otp_challenges')->where('status', 'PENDING')->count())->toBe(1);
});
