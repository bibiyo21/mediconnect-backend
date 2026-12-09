<?php

use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Payouts\Exceptions\PayoutRefused;
use App\Modules\Payouts\Services\PayoutAccounts;
use App\Modules\Payouts\Services\PayoutOperations;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Payout races on real parallel database sessions with committed data (CLAUDE.md §28.4). The balance is derived from the ledger under a
 * row lock on the doctor, so payouts at the same moment can never be more than the withdrawable amount, and a payout is paid or
 * cancelled, never both.
 */

beforeEach(function () {
    config(['appointments.lock_timeout_ms' => 5000, 'payouts.account_change_hold_hours' => 0]);
    fresh_test_database();
    $this->seed(RbacSeeder::class);
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);
    [$this->doctor] = payout_doctor();
    $this->maker = account(Role::FinanceOfficer);
    $this->checker = account(Role::FinanceOfficer);
    $this->third = account(Role::FinanceOfficer);
    $account = app(PayoutAccounts::class)->set($this->doctor->id, ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana Santos', 'account_number' => PAYOUT_ACCOUNT_NUMBER], $this->maker, 'Verified against the letter');
    app(PayoutAccounts::class)->verify($this->doctor->id, $account->id, $this->checker, 'Checked the holder name and last four digits');
    earn($this->doctor, 100000);
});

afterEach(fn () => fresh_test_database());

/** The books after any race: balanced, and the doctor's payable never negative nor more than earned. */
function books_hold(string $doctorId): void
{
    $total = DB::table('financial_ledger')->selectRaw("SUM(CASE WHEN direction = 'D' THEN amount ELSE 0 END) AS d, SUM(CASE WHEN direction = 'C' THEN amount ELSE 0 END) AS c")->first();
    expect((int) $total->d)->toBe((int) $total->c)
        ->and(account_balance('DOCTOR_PAYABLE', $doctorId))->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100000);
}

it('never reserves more than the balance when two payouts are created together', function () {
    $doctor = $this->doctor->id;
    $maker = $this->maker;
    $create = function () use ($doctor, $maker) {
        app(PayoutOperations::class)->create($doctor, 60000, $maker);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$create, $create]));
    sort($outcomes);

    expect($outcomes)->toBe([PayoutRefused::class, 'ok'])
        ->and(DB::table('doctor_payouts')->count())->toBe(1)->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT')->count())->toBe(1)
        ->and(account_balance('DOCTOR_PAYABLE', $doctor))->toBe(40000)->and(account_balance('PAYOUT_CLEARING', $doctor))->toBe(60000);
    books_hold($doctor);
});

it('pays out exactly what exists when several payouts are created at once', function () {
    $doctor = $this->doctor->id;
    $maker = $this->maker;
    $create = function () use ($doctor, $maker) {
        app(PayoutOperations::class)->create($doctor, 50000, $maker);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$create, $create, $create]));
    sort($outcomes);

    expect($outcomes)->toBe([PayoutRefused::class, 'ok', 'ok'])
        ->and(DB::table('doctor_payouts')->count())->toBe(2)->and(account_balance('DOCTOR_PAYABLE', $doctor))->toBe(0)->and(account_balance('PAYOUT_CLEARING', $doctor))->toBe(100000);
    books_hold($doctor);
});

it('lets exactly one of an approval and a cancel that saw DRAFT win, and a stale cancel never cancels the approved payout', function () {
    $payout = app(PayoutOperations::class)->create($this->doctor->id, 60000, $this->maker)->id;
    [$checker, $third] = [$this->checker, $this->third];
    $approve = function () use ($payout, $checker) {
        app(PayoutOperations::class)->approve($payout, $checker, 'Checked the amount');

        return true;
    };
    $cancel = function () use ($payout, $third) {
        app(PayoutOperations::class)->cancel($payout, $third, 'Wrong doctor chosen', 'DRAFT');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$approve, $cancel]));

    $status = DB::table('doctor_payouts')->where('id', $payout)->value('status');
    $reversals = DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->count();
    expect(array_count_values($outcomes)['ok'] ?? 0)->toBe(1)->and($status)->toBeIn(['APPROVED', 'CANCELLED'])
        ->and($reversals)->toBe($status === 'CANCELLED' ? 1 : 0)
        ->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe($status === 'CANCELLED' ? 0 : 60000);
    books_hold($this->doctor->id);
});

it('is paid or cancelled, never both, when a payment and a cancellation arrive together', function () {
    $ops = app(PayoutOperations::class);
    $payout = $ops->create($this->doctor->id, 60000, $this->maker)->id;
    $ops->approve($payout, $this->checker, 'Checked the amount');
    [$maker, $third] = [$this->maker, $this->third];
    $pay = function () use ($payout, $maker) {
        app(PayoutOperations::class)->markPaid($payout, $maker, 'BDO-2027-0100');

        return true;
    };
    $cancel = function () use ($payout, $third) {
        app(PayoutOperations::class)->cancel($payout, $third, 'Transfer was not made', 'APPROVED');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$pay, $cancel]));
    sort($outcomes);

    expect($outcomes)->toBe([PayoutRefused::class, 'ok']);
    $status = DB::table('doctor_payouts')->where('id', $payout)->value('status');
    $settled = DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count();
    $released = DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->count();
    expect([$status, $settled, $released])->toBeIn([['PAID', 1, 0], ['CANCELLED', 0, 1]]);
    books_hold($this->doctor->id);
});

it('records a transfer once when it is marked paid twice at once', function () {
    $ops = app(PayoutOperations::class);
    $payout = $ops->create($this->doctor->id, 60000, $this->maker)->id;
    $ops->approve($payout, $this->checker, 'Checked the amount');
    $maker = $this->maker;
    $pay = function () use ($payout, $maker) {
        app(PayoutOperations::class)->markPaid($payout, $maker, 'BDO-2027-0101');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$pay, $pay]));
    sort($outcomes);

    expect($outcomes)->toBe([PayoutRefused::class, 'ok'])->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count())->toBe(1)
        ->and(DB::table('doctor_payouts')->where('id', $payout)->value('status'))->toBe('PAID')->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(0);
    books_hold($this->doctor->id);
});

it('accepts one bank reference only when two payouts record it at once', function () {
    $ops = app(PayoutOperations::class);
    $first = $ops->create($this->doctor->id, 50000, $this->maker)->id;
    $second = $ops->create($this->doctor->id, 50000, $this->maker)->id;
    foreach ([$first, $second] as $id) {
        $ops->approve($id, $this->checker, 'Checked the amount');
    }
    $maker = $this->maker;
    $pay = fn (string $id) => function () use ($id, $maker) {
        app(PayoutOperations::class)->markPaid($id, $maker, 'BDO-2027-0102');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$pay($first), $pay($second)]));
    sort($outcomes);

    expect($outcomes)->toBe([PayoutRefused::class, 'ok'])->and(DB::table('doctor_payouts')->where('status', 'PAID')->count())->toBe(1)
        ->and(DB::table('doctor_payouts')->where('status', 'APPROVED')->count())->toBe(1)->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count())->toBe(1);
    books_hold($this->doctor->id);
});

it('keeps one active destination when the same number is set for two doctors at once', function () {
    [$other] = payout_doctor('Dr. Ben Reyes');
    [$a, $b, $maker] = [$this->doctor->id, $other->id, $this->maker];
    $set = fn (string $doctor) => function () use ($doctor, $maker) {
        app(PayoutAccounts::class)->set($doctor, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Shared Name', 'account_number' => '5551234567890'], $maker, 'Verified against the letter');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$set($a), $set($b)]));
    sort($outcomes);

    expect($outcomes)->toBe([PayoutRefused::class, 'ok'])
        ->and(DB::table('payout_accounts')->where('status', 'ACTIVE')->where('account_last4', '7890')->count())->toBe(1);
});

it('never approves a payout to an account retired at the same moment', function () {
    $payout = app(PayoutOperations::class)->create($this->doctor->id, 60000, $this->maker)->id;
    [$doctor, $maker, $checker] = [$this->doctor->id, $this->maker, $this->checker];
    $approve = function () use ($payout, $checker) {
        app(PayoutOperations::class)->approve($payout, $checker, 'Checked the amount');

        return true;
    };
    $change = function () use ($doctor, $maker) {
        app(PayoutAccounts::class)->set($doctor, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Ana Santos', 'account_number' => '9876543210123'], $maker, 'Verified against the letter');

        return true;
    };

    $results = wi_race([$approve, $change]);
    $outcomes = wi_outcomes($results);
    $status = DB::table('doctor_payouts')->where('id', $payout)->value('status');
    $accountStatus = DB::table('payout_accounts')->where('id', DB::table('doctor_payouts')->where('id', $payout)->value('payout_account_id'))->value('status');

    // Either the approval came first (the change is refused while it stands) or the change came first (the approval is refused): never both.
    sort($outcomes);
    expect($outcomes)->toBe([PayoutRefused::class, 'ok'])
        ->and([$status, $accountStatus])->toBeIn([['APPROVED', 'ACTIVE'], ['DRAFT', 'RETIRED']])
        ->and(DB::table('payout_accounts')->where('status', 'ACTIVE')->count())->toBe(1);
    books_hold($doctor);
});

it('records a transfer made to the named account, and a competing account change is refused or comes after it', function () {
    $ops = app(PayoutOperations::class);
    $payout = $ops->create($this->doctor->id, 60000, $this->maker)->id;
    $ops->approve($payout, $this->checker, 'Checked the amount');
    [$doctor, $maker] = [$this->doctor->id, $this->maker];
    $pay = function () use ($payout, $maker) {
        app(PayoutOperations::class)->markPaid($payout, $maker, 'BDO-2027-0200');

        return true;
    };
    $change = function () use ($doctor, $maker) {
        app(PayoutAccounts::class)->set($doctor, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Ana Santos', 'account_number' => '9876543210123'], $maker, 'Verified against the letter');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$pay, $change]));

    // The payment is never the refused one: it either wins, or runs after a change that was itself refused. Finance is never told to cancel and pay again.
    expect($outcomes)->toContain('ok')->and(array_diff($outcomes, [PayoutRefused::class, 'ok']))->toBe([])
        ->and(DB::table('doctor_payouts')->where('id', $payout)->value('status'))->toBe('PAID')
        ->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count())->toBe(1)
        ->and(DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->count())->toBe(0)
        ->and(DB::table('payout_accounts')->where('status', 'ACTIVE')->count())->toBe(1);
    books_hold($doctor);
});

it('never verifies an account that was changed at the same moment: the verifier only confirms what they saw', function () {
    [$other] = payout_doctor('Dr. Ben Reyes');
    $service = app(PayoutAccounts::class);
    $seen = $service->set($other->id, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Ben Reyes', 'account_number' => '5550001112223'], $this->maker, 'Verified against the letter')->id;
    [$doctor, $maker, $checker] = [$other->id, $this->maker, $this->checker];
    $verify = function () use ($doctor, $seen, $checker) {
        app(PayoutAccounts::class)->verify($doctor, $seen, $checker, 'Checked the holder name and last four digits');

        return true;
    };
    $change = function () use ($doctor, $maker) {
        app(PayoutAccounts::class)->set($doctor, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Ben Reyes', 'account_number' => '5559998887776'], $maker, 'Verified against the letter');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$verify, $change]));
    sort($outcomes);

    // Either the verification came first (the change then retires the verified account) or the change came first (the verification is refused as stale).
    expect($outcomes)->toBeIn([['ok', 'ok'], [PayoutRefused::class, 'ok']])
        ->and(DB::table('payout_accounts')->where('doctor_profile_id', $doctor)->where('status', 'ACTIVE')->value('verified_at'))->toBeNull()
        ->and(DB::table('payout_accounts')->where('doctor_profile_id', $doctor)->whereNotNull('verified_at')->where('id', '<>', $seen)->count())->toBe(0);
});

it('verifies once when two different people verify the same account together', function () {
    [$other] = payout_doctor('Dr. Ben Reyes');
    $seen = app(PayoutAccounts::class)->set($other->id, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Ben Reyes', 'account_number' => '5550001112223'], $this->maker, 'Verified against the letter')->id;
    [$doctor, $one, $two] = [$other->id, $this->checker, $this->third];
    $verifyBy = fn ($who) => function () use ($doctor, $seen, $who) {
        app(PayoutAccounts::class)->verify($doctor, $seen, $who, 'Checked the holder name and last four digits');

        return true;
    };

    expect(wi_outcomes(wi_race([$verifyBy($one), $verifyBy($two)])))->toBe(['ok', 'ok'])
        ->and(DB::table('audit_logs')->where('action', 'payouts.account_verified')->count())->toBe(2) // beforeEach verified the first doctor's account; this doctor's only once
        ->and(DB::table('notifications')->where('type', 'payouts.account_verified')->count())->toBe(2)
        ->and(DB::table('payout_accounts')->where('id', $seen)->value('verified_by'))->toBeIn([$one->id, $two->id]);
});

it('refuses a payout row that names an unverified account, in the application and in PostgreSQL (rows that predate the trigger)', function () {
    [$other] = payout_doctor('Dr. Ben Reyes');
    $unverified = app(PayoutAccounts::class)->set($other->id, ['method' => 'BANK', 'bank_code' => 'BPI', 'account_name' => 'Ben Reyes', 'account_number' => '5550001112223'], $this->maker, 'Verified against the letter')->id;
    $row = fn (string $id, string $status, array $more = []) => ['id' => $id, 'doctor_profile_id' => $other->id, 'payout_account_id' => $unverified, 'net_amount' => 60000, 'currency' => 'PHP',
        'status' => $status, 'created_by' => $this->maker->id, 'created_at' => now(), 'updated_at' => now(), ...$more];

    // New rows are refused outright ...
    expect(fn () => DB::table('doctor_payouts')->insert($row((string) Str::uuid7(), 'DRAFT')))->toThrow(QueryException::class, 'not verified');

    // ... so a row that predates the trigger is written with it switched off (as the table owner), as it was before the rule existed.
    $owner = DB::connection('pgsql_owner');
    $owner->statement('ALTER TABLE doctor_payouts DISABLE TRIGGER doctor_payouts_account_verified');
    $draft = (string) Str::uuid7();
    DB::table('doctor_payouts')->insert($row($draft, 'DRAFT'));
    $owner->statement('ALTER TABLE doctor_payouts ENABLE TRIGGER doctor_payouts_account_verified');

    // The application refuses to approve it, and so does the database if the application were bypassed.
    expect(fn () => app(PayoutOperations::class)->approve($draft, $this->checker, 'Checked the amount and account'))->toThrow(PayoutRefused::class, 'has not been verified')
        ->and(fn () => DB::table('doctor_payouts')->where('id', $draft)->update(['status' => 'APPROVED', 'approved_by' => $this->checker->id, 'approved_at' => now()]))->toThrow(QueryException::class, 'not verified')
        ->and(DB::table('doctor_payouts')->where('id', $draft)->value('status'))->toBe('DRAFT');

    // Once a different person has verified the account, the payout moves on.
    app(PayoutAccounts::class)->verify($other->id, $unverified, $this->checker, 'Checked the holder name and last four digits');
    expect(app(PayoutOperations::class)->approve($draft, $this->checker, 'Checked the amount and account')->status)->toBe('APPROVED');
});

it('never both pays the doctor and opens a refund for the same money when a payout and the refund request arrive together (refund-after-payout guard)', function () {
    $case = earn($this->doctor, 100000); // the beforeEach already earned one: a second, equal COMPLETED payment, both past the hold
    $payer = (string) DB::table('payments')->where('id', $case['payment'])->value('payer_user_id');
    [$doctor, $maker] = [$this->doctor->id, $this->maker];
    // 200,000 is withdrawable until a refund is open on the second payment, then only 100,000. A cancellation cannot reach a COMPLETED
    // appointment through the API, so the refund is asked for through its service, as PaymentTest does.
    $create = function () use ($doctor, $maker) {
        app(PayoutOperations::class)->create($doctor, 200000, $maker);

        return true;
    };
    $request = function () use ($case, $payer) {
        app(CancellationRefunds::class)->request($case['appointment'], RefundEligibility::Full, true, $payer, null);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$create, $request]));

    $refunded = DB::table('refunds')->where('payment_id', $case['payment'])->exists();
    $paid = DB::table('doctor_payouts')->count() === 1;
    expect($refunded xor $paid)->toBeTrue() // exactly one: the doctor is never paid money that is being refunded
        ->and(collect($outcomes)->reject(fn ($o) => $o === 'ok')->all())->each->toBeIn([PayoutRefused::class])
        ->and(DB::table('audit_logs')->where('action', 'refunds.not_requested')->count())->toBe($paid ? 1 : 0)
        ->and(account_balance('DOCTOR_PAYABLE', $doctor))->toBeGreaterThanOrEqual(0);
    $total = DB::table('financial_ledger')->selectRaw("SUM(CASE WHEN direction = 'D' THEN amount ELSE 0 END) AS d, SUM(CASE WHEN direction = 'C' THEN amount ELSE 0 END) AS c")->first();
    expect((int) $total->d)->toBe((int) $total->c);
});
