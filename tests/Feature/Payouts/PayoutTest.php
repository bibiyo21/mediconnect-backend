<?php

use App\Modules\Authentication\Models\UserDevice;
use App\Modules\Notifications\Contracts\PushGateway;
use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Notifications\Jobs\SendPushNotification;
use App\Modules\Payouts\Exceptions\PayoutRefused;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Payouts\Services\PayoutAccounts;
use App\Modules\Payouts\Services\PayoutConflicts;
use App\Modules\Payouts\Services\PayoutNotices;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use App\Shared\Logging\RedactSensitiveData;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Increment 6.4: manual doctor payouts (D-08). The amount comes from the ledger under a lock, a payout is approved by someone other than its
 * creator, every money step posts a balanced entry once, and the account number never appears in a response, the audit log or a plain column.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    config(['payouts.account_change_hold_hours' => 0]); // the hold has its own test; tokens do not survive the time travel it needs
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);
    [$this->doctor, $this->doctorHeaders] = payout_doctor();
    [$this->maker, $this->makerHeaders] = admin_session(Role::FinanceOfficer);
    [$this->checker, $this->checkerHeaders] = admin_session(Role::FinanceOfficer);
});

/** An account set, and PHP 1,000.00 earned long ago (completed 30 days ago, past the hold). */
function ready_doctor(object $test, int $earned = 100000): void
{
    set_account($test->makerHeaders, $test->doctor->id)->assertOk();
    verify_account($test->checkerHeaders, $test->doctor->id)->assertOk();
    earn($test->doctor, $earned);
}

function new_payout(object $test, int $amount, ?array $headers = null): string
{
    return po('POST', 'admin/payouts', $headers ?? $test->makerHeaders, ['doctor_profile_id' => $test->doctor->id, 'amount' => $amount])->assertCreated()->json('data.id');
}

function step(string $payoutId, string $action, array $headers, array $body = [], ?string $key = null)
{
    return po('POST', "admin/payouts/{$payoutId}/{$action}", $headers, $body, $key);
}

/** Runs a statement PostgreSQL must refuse, inside a savepoint so the test's transaction survives the error. */
function refused(Closure $statement): Closure
{
    return fn () => DB::transaction($statement);
}

/** A push gateway that records what it is asked to send (and throws when told to). */
function payout_push_gateway(bool $fail = false): object
{
    $gateway = new class($fail) implements PushGateway
    {
        /** @var list<array{title: string, body: string, tokens: list<string>}> */
        public array $calls = [];

        public function __construct(private readonly bool $fail) {}

        public function send(string $notificationId, string $type, string $title, string $body, array $deviceTokens, string $collapseKey): bool
        {
            $this->calls[] = ['title' => $title, 'body' => $body, 'tokens' => $deviceTokens];
            if ($this->fail) {
                throw new RuntimeException('push down');
            }

            return true;
        }
    };
    app()->instance(PushGateway::class, $gateway);

    return $gateway;
}

/** A device with a push token, so the push job has somewhere to send. */
function payout_device(User $user, string $token): void
{
    $device = new UserDevice(['platform' => 'ANDROID']);
    $device->user()->associate($user)->save();
    DB::table('device_tokens')->insert(['id' => (string) Str::uuid7(), 'user_device_id' => $device->id, 'provider' => 'FCM', 'token' => $token, 'last_registered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    sign_in_device($device->id);
}

/** Runs every PUSH delivery still waiting (the queue does this in production; a test that does not fake the queue has already run it). */
function run_queued_pushes(): void
{
    foreach (DB::table('notification_deliveries')->where('channel', 'PUSH')->where('status', 'QUEUED')->pluck('notification_id') as $id) {
        (new SendPushNotification((string) $id))->handle(app(PushGateway::class));
    }
}

const OK_REASON = ['reason' => 'Checked the amount and account'];

describe('payout account', function () {
    it('stores the number encrypted and returns the last four digits only', function () {
        $response = set_account($this->makerHeaders, $this->doctor->id)->assertOk()->assertJsonPath('data.last4', '8901')->assertJsonPath('data.masked_number', '•••• 8901');

        expect($response->getContent())->not->toContain(PAYOUT_ACCOUNT_NUMBER);
        $row = DB::table('payout_accounts')->first();
        expect($row->account_number_encrypted)->not->toContain(PAYOUT_ACCOUNT_NUMBER)->and($row->account_name_encrypted)->not->toContain('Ana Santos')
            ->and($row->account_last4)->toBe('8901')->and($row->account_number_hash)->toMatch('/^[0-9a-f]{64}$/')
            ->and($row->account_number_hash)->not->toBe(hash('sha256', PAYOUT_ACCOUNT_NUMBER))
            ->and(PayoutAccount::query()->first()->account_number_encrypted)->toBe(PAYOUT_ACCOUNT_NUMBER);
        // Nowhere in plain text: not in any column of the account row, the audit log, nor the idempotency record.
        expect(json_encode(DB::table('payout_accounts')->get()))->not->toContain(PAYOUT_ACCOUNT_NUMBER)
            ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain(PAYOUT_ACCOUNT_NUMBER)
            ->and(json_encode(DB::table('idempotency_keys')->get()))->not->toContain(PAYOUT_ACCOUNT_NUMBER);
        $audit = DB::table('audit_logs')->where('action', 'payouts.account_set')->first();
        expect($audit->changes)->toContain('8901')->and($audit->subject_id)->toBe($row->id);
    });

    it('is never echoed in a validation error, a read, or the log scrubber', function () {
        $bad = po('PUT', "admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders, ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana', 'account_number' => '12-AB-345678', 'reason' => 'Verified against the letter'])->assertStatus(422);
        expect($bad->getContent())->not->toContain('12-AB-345678');
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        $read = po_read("admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders)->assertOk()->assertJsonPath('data.account.last4', '8901');
        expect($read->getContent())->not->toContain(PAYOUT_ACCOUNT_NUMBER);
        $scrubbed = RedactSensitiveData::scrubArray(['account_number' => PAYOUT_ACCOUNT_NUMBER, 'account_number_encrypted' => 'x', 'account_number_hash' => 'y', 'account_name' => 'Ana Santos', 'nested' => ['account_number' => PAYOUT_ACCOUNT_NUMBER]]);
        expect(json_encode($scrubbed))->not->toContain(PAYOUT_ACCOUNT_NUMBER)->not->toContain('Ana Santos');
    });

    it('retires the old account, keeps one active, ignores the same number again, and refuses a number active for another doctor', function () {
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        set_account($this->makerHeaders, $this->doctor->id)->assertOk(); // same destination: nothing changes
        expect(DB::table('payout_accounts')->count())->toBe(1);
        set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk()->assertJsonPath('data.last4', '0123');
        expect(DB::table('payout_accounts')->where('status', 'ACTIVE')->count())->toBe(1)->and(DB::table('payout_accounts')->where('status', 'RETIRED')->count())->toBe(1);

        [$other] = payout_doctor('Dr. Ben Reyes');
        set_account($this->makerHeaders, $other->id, '9876543210123', 'BPI')->assertStatus(422)->assertJsonPath('reason_code', 'account_in_use');
        set_account($this->makerHeaders, $other->id, PAYOUT_ACCOUNT_NUMBER)->assertOk(); // the retired number may be reused
        set_account($this->makerHeaders, (string) Str::uuid7())->assertNotFound();
    });

    it('cannot change a stored destination, even by SQL', function () {
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        expect(fn () => DB::table('payout_accounts')->update(['account_last4' => '0000']))->toThrow(QueryException::class)
            ->and(fn () => DB::table('payout_accounts')->delete())->toThrow(QueryException::class);
    });
});

describe('withdrawable balance', function () {
    it('counts only completed appointments past the hold, with no open refund, net of commission', function () {
        $done = earn($this->doctor, 65000, commission: 2000);
        earn($this->doctor, 30000, status: 'CONFIRMED');
        earn($this->doctor, 20000, completedAt: CarbonImmutable::now()->subDay()); // inside the 3-day hold
        earn($this->doctor, 10000, completedAt: CarbonImmutable::now()->subDays(4));
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(63000 + 10000);

        $refund = open_refund($done['payment']);
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(10000);
        foreach (['APPROVED', 'PROCESSING', 'FAILED'] as $status) {
            DB::table('refunds')->where('id', $refund)->delete();
            $refund = open_refund($done['payment'], $status);
            expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(10000);
        }
        DB::table('refunds')->where('id', $refund)->update(['status' => 'SUCCEEDED']);
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(73000); // a finished refund holds nothing (its release is in the ledger)
    });

    it('releases the hold when a refund is rejected, and is zero for a doctor with no earnings', function () {
        $done = earn($this->doctor, 40000);
        open_refund($done['payment'], 'REJECTED');
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000);
        [$other] = payout_doctor('Dr. Ben Reyes');
        expect(withdrawable($this->makerHeaders, $other->id))->toBe(0);
    });

    it('shows the settings Finance needs and refuses a non-finance role', function () {
        po_read("admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders)->assertOk()->assertJsonPath('data.account', null)
            ->assertJsonPath('data.minimum_amount.amount', 50000)->assertJsonPath('data.hold_days_after_completion', 3);
        po_read("admin/doctors/{$this->doctor->id}/payout-account", $this->doctorHeaders)->assertForbidden();
        po_read("admin/doctors/{$this->doctor->id}/payout-account", clinic_with_manager()[2])->assertForbidden();
        po_read('admin/doctors/'.Str::uuid7().'/payout-account', $this->makerHeaders)->assertNotFound();
    });
});

describe('creating a payout', function () {
    it('reserves the amount in the ledger and takes it out of the withdrawable balance', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);

        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT')
            ->and(payout_lines())->toBe(['PAYOUT DOCTOR_PAYABLE D 60000', 'PAYOUT PAYOUT_CLEARING C 60000'])
            ->and(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000)
            ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(40000)
            ->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(60000);
        po_read("admin/payouts/{$id}", $this->makerHeaders)->assertOk()->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.amount.amount', 60000)
            ->assertJsonPath('data.account.last4', '8901')->assertJsonPath('data.can_approve', false)->assertJsonPath('data.doctor_name', 'Dr. Ana Santos');
        po_read("admin/payouts/{$id}", $this->checkerHeaders)->assertJsonPath('data.can_approve', true);
        expect(DB::table('audit_logs')->where('action', 'payouts.created')->count())->toBe(1);
    });

    it('refuses more than the withdrawable balance, below the minimum, and a doctor with no account', function () {
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(409)->assertJsonPath('reason_code', 'no_payout_account');
        ready_doctor($this);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 100001])->assertStatus(422)->assertJsonPath('reason_code', 'exceeds_withdrawable')->assertJsonValidationErrors('amount');
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 49999])->assertStatus(422)->assertJsonPath('reason_code', 'below_minimum');
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 0])->assertStatus(422);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 12.5])->assertStatus(422);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => (string) Str::uuid7(), 'amount' => 60000])->assertNotFound();
        expect(DB::table('doctor_payouts')->count())->toBe(0)->and(payout_lines())->toBe([]);
    });

    it('cannot pay the same money twice: payouts together never exceed the balance', function () {
        ready_doctor($this);
        new_payout($this, 60000);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(422)->assertJsonPath('reason_code', 'exceeds_withdrawable');
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 40001])->assertStatus(422)->assertJsonPath('reason_code', 'below_minimum'); // the rest is under the minimum
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000);
        earn($this->doctor, 10000);
        new_payout($this, 50000);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertStatus(422)->assertJsonPath('reason_code', 'exceeds_withdrawable');
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0);
    });

    it('waits after the destination account is set or changed', function () {
        config(['payouts.account_change_hold_hours' => 24]);
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id)->assertOk(); // verifying at once does not shorten the hold
        earn($this->doctor, 100000);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_recent');
        $this->travel(25)->hours();
        [, $headers] = admin_session(Role::FinanceOfficer); // the earlier sessions have expired
        [, $verifier] = admin_session(Role::FinanceOfficer);
        new_payout($this, 60000, $headers);
        set_account($headers, $this->doctor->id, '9876543210123', 'BPI')->assertOk(); // a draft moved no money: the account may change
        po('POST', 'admin/payouts', $headers, ['doctor_profile_id' => $this->doctor->id, 'amount' => 20000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_unverified');
        verify_account($verifier, $this->doctor->id)->assertOk();
        po('POST', 'admin/payouts', $headers, ['doctor_profile_id' => $this->doctor->id, 'amount' => 20000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_recent');
    });

    it('needs both a verification and the hold to have passed, in either order', function () {
        config(['payouts.account_change_hold_hours' => 24]);
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        earn($this->doctor, 100000);
        $this->travel(25)->hours(); // the hold has passed, but nobody has verified
        [, $maker] = admin_session(Role::FinanceOfficer);
        [, $verifier] = admin_session(Role::FinanceOfficer);
        po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_unverified');
        verify_account($verifier, $this->doctor->id)->assertOk();
        new_payout($this, 60000, $maker);
        // A change starts a new hold and a new verification: it is refused for the unverified account first, then for the hold.
        $this->travel(25)->hours();
        [, $maker] = admin_session(Role::FinanceOfficer);
        [, $verifier] = admin_session(Role::FinanceOfficer);
        DB::table('doctor_payouts')->update(['status' => 'CANCELLED', 'cancelled_by' => $this->checker->id, 'cancelled_at' => now(), 'cancel_reason' => 'test']);
        set_account($maker, $this->doctor->id, '9876543210123', 'BPI')->assertOk();
        po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $this->doctor->id, 'amount' => 20000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_unverified');
        verify_account($verifier, $this->doctor->id)->assertOk();
        po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $this->doctor->id, 'amount' => 20000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_recent');
    });

    it('does not let a doctor be paid by themselves', function () {
        ready_doctor($this);
        DB::table('doctor_profiles')->where('id', $this->doctor->id)->update(['user_id' => $this->maker->id]);
        $headers = $this->makerHeaders;
        po('POST', 'admin/payouts', $headers, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertForbidden();
        po('PUT', "admin/doctors/{$this->doctor->id}/payout-account", $headers, ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana', 'account_number' => '0099887766', 'reason' => 'Own account'])->assertForbidden();
    });
});

describe('maker-checker, payment and cancellation', function () {
    it('lets only another person approve, then records the transfer with the bank reference', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);

        step($id, 'approve', $this->makerHeaders, OK_REASON)->assertForbidden();
        step($id, 'mark-paid', $this->checkerHeaders, ['bank_reference' => 'BDO-2027-0001'])->assertStatus(409)->assertJsonPath('reason_code', 'invalid_state');
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.approved_by', $this->checker->id);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertStatus(409)->assertJsonPath('reason_code', 'invalid_state');
        expect(payout_lines())->toHaveCount(2); // approving moves no money

        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'bdo-2027-0001'])->assertOk()->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.bank_reference', 'BDO-2027-0001');
        expect(payout_lines())->toBe(['PAYOUT DOCTOR_PAYABLE D 60000', 'PAYOUT PAYOUT_CLEARING C 60000', 'PAYOUT_SETTLEMENT PAYOUT_CLEARING D 60000', 'PAYOUT_SETTLEMENT GATEWAY_CLEARING C 60000'])
            ->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(0)->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(40000)
            ->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->value('provider_reference'))->toBe('BDO-2027-0001')
            ->and(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000);
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0002'])->assertStatus(409);
        step($id, 'cancel', $this->makerHeaders, [...OK_REASON, 'expected_status' => 'PAID'])->assertStatus(409)->assertJsonPath('reason_code', 'invalid_state');
        expect(DB::table('audit_logs')->whereIn('action', ['payouts.created', 'payouts.approved', 'payouts.paid'])->count())->toBe(3)
            ->and(json_encode(DB::table('audit_logs')->where('action', 'like', 'payouts.%')->get()))->not->toContain('BDO-2027')->not->toContain(PAYOUT_ACCOUNT_NUMBER);
    });

    it('cancels a draft or an approved payout and returns the reserve once; a paid one is final', function () {
        ready_doctor($this);
        $draft = new_payout($this, 60000);
        step($draft, 'cancel', $this->checkerHeaders, ['reason' => 'x'])->assertStatus(422);
        step($draft, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.cancel_reason', OK_REASON['reason']);
        expect(payout_lines())->toBe(['PAYOUT DOCTOR_PAYABLE D 60000', 'PAYOUT PAYOUT_CLEARING C 60000', 'REVERSAL PAYOUT_CLEARING D 60000', 'REVERSAL DOCTOR_PAYABLE C 60000'])
            ->and(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(100000)->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(0);
        step($draft, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'CANCELLED'])->assertStatus(409);
        step($draft, 'approve', $this->checkerHeaders, OK_REASON)->assertStatus(409);

        $approved = new_payout($this, 100000);
        step($approved, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        step($approved, 'cancel', $this->makerHeaders, [...OK_REASON, 'expected_status' => 'APPROVED'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        step($approved, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0003'])->assertStatus(409);
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(100000)->and(DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->count())->toBe(2);
    });

    it('refuses a stale cancel after the payout was approved, and changes nothing (M-1)', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk(); // another operator, while the first page still shows DRAFT
        $linesBefore = payout_lines();
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertJsonPath('errors.current_status.0', 'APPROVED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('APPROVED')
            ->and(payout_lines())->toBe($linesBefore)
            ->and(DB::table('audit_logs')->where('action', 'payouts.cancelled')->count())->toBe(0);
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'APPROVED'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    });

    it('refuses a stale approve after the payout was cancelled', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertOk();
        step($id, 'approve', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertJsonPath('errors.current_status.0', 'CANCELLED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('CANCELLED');
    });

    it('refuses mark-paid when the payout is not in the status the page showed, and accepts a matching one', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0011', 'expected_status' => 'DRAFT'])->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertJsonPath('errors.current_status.0', 'APPROVED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('APPROVED');
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0011', 'expected_status' => 'APPROVED'])->assertOk()->assertJsonPath('data.status', 'PAID');
    });

    it('requires expected_status to cancel, but not to approve or mark paid, and rejects an unknown one', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        step($id, 'cancel', $this->checkerHeaders, OK_REASON)->assertStatus(422)->assertJsonValidationErrors('expected_status');
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'NOPE'])->assertStatus(422);
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT');
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0012'])->assertOk();
    });

    it('replays a cancel with the same key and does not re-check the status', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        $key = (string) Str::uuid7();
        $body = [...OK_REASON, 'expected_status' => 'DRAFT'];
        step($id, 'cancel', $this->checkerHeaders, $body, $key)->assertOk();
        step($id, 'cancel', $this->checkerHeaders, $body, $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    });

    it('will not record a bank reference twice, or a malformed one', function () {
        ready_doctor($this);
        $first = new_payout($this, 50000);
        $second = new_payout($this, 50000);
        foreach ([$first, $second] as $id) {
            step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        }
        step($first, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'REF-000001'])->assertOk();
        step($second, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'ref-000001'])->assertStatus(422)->assertJsonPath('reason_code', 'reference_in_use');
        step($second, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'no spaces allowed'])->assertStatus(422);
        step($second, 'mark-paid', $this->makerHeaders, [])->assertStatus(422);
        expect(DB::table('doctor_payouts')->where('id', $second)->value('status'))->toBe('APPROVED')->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count())->toBe(1);
    });

    it('refuses approval of a draft whose destination account has changed, and says to make a new one', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk(); // a draft moved no money: the account may change
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_changed')
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Cancel it and make a new one'));
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id)->assertOk(); // the new account needs its own second person
        $again = new_payout($this, 60000);
        step($again, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
    });

    it('refuses an account change while an approved payout waits, and allows it after the payout is paid or cancelled', function () {
        ready_doctor($this, 200000);
        $id = new_payout($this, 60000);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();

        $refusal = set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertStatus(409)->assertJsonPath('reason_code', 'open_payout');
        expect($refusal->json('message'))->toContain('cancel that payout first')->toContain('record it as paid')
            ->and(DB::table('payout_accounts')->where('status', 'ACTIVE')->value('account_last4'))->toBe('8901');
        // The same destination again changes nothing, so it is not refused.
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        // A holder-name change is a change too.
        po('PUT', "admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders, ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana S. Santos', 'account_number' => PAYOUT_ACCOUNT_NUMBER, 'reason' => 'Name corrected'])
            ->assertStatus(409)->assertJsonPath('reason_code', 'open_payout');

        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0020'])->assertOk(); // the payment records the transfer to the account it named
        set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();

        $second = new_payout($this, 60000);
        step($second, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        set_account($this->makerHeaders, $this->doctor->id)->assertStatus(409);
        step($second, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'APPROVED'])->assertOk();
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
    });

    it('does not tell Finance to cancel an approved payout whose account has gone, because the transfer may have been made', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        // Data from before the rule: the account was retired under an approved payout. Retiring is the one change the trigger allows.
        DB::table('payout_accounts')->where('status', 'ACTIVE')->update(['status' => 'RETIRED', 'retired_at' => now(), 'retired_by' => $this->maker->id]);

        $refusal = step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0021'])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_changed');
        expect($refusal->json('message'))->toContain('check with the bank')->toContain('do not cancel')->not->toContain('Cancel it and make a new one')
            ->and(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('APPROVED')
            ->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count())->toBe(0);
    });

    it('does not let the paid doctor act on their own payout', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        DB::table('doctor_profiles')->where('id', $this->doctor->id)->update(['user_id' => $this->checker->id]);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertForbidden();
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertForbidden();
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT');
    });
});

describe('idempotency and step-up', function () {
    it('replays the same key once, rejects a changed body, and demands a key', function () {
        ready_doctor($this);
        $key = (string) Str::uuid7();
        $body = ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000];
        $first = po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertCreated();
        $replay = po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        expect($replay->json('data.id'))->toBe($first->json('data.id'))->and(DB::table('doctor_payouts')->count())->toBe(1)
            ->and(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT')->count())->toBe(1);
        po('POST', 'admin/payouts', $this->makerHeaders, [...$body, 'amount' => 50000], $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

        app('auth')->forgetGuards();
        $this->postJson('/api/v1/admin/payouts', $body, $this->makerHeaders)->assertStatus(400);
        $id = $first->json('data.id');
        $approveKey = (string) Str::uuid7();
        step($id, 'approve', $this->checkerHeaders, OK_REASON, $approveKey)->assertOk();
        step($id, 'approve', $this->checkerHeaders, OK_REASON, $approveKey)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $payKey = (string) Str::uuid7();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0005'], $payKey)->assertOk();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0005'], $payKey)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        expect(DB::table('payment_transactions')->where('transaction_type', 'PAYOUT_SETTLEMENT')->count())->toBe(1);
    });

    it('replays a payout_status_changed 409 with the same key and body, and refuses the same key with another expected_status', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000); // DRAFT

        $approveKey = (string) Str::uuid7();
        $approve = [...OK_REASON, 'expected_status' => 'APPROVED']; // stale: the payout is still DRAFT
        step($id, 'approve', $this->checkerHeaders, $approve, $approveKey)->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertJsonPath('errors.current_status.0', 'DRAFT');
        step($id, 'approve', $this->checkerHeaders, $approve, $approveKey)->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertHeader('Idempotency-Replayed', 'true');
        step($id, 'approve', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'], $approveKey)->assertStatus(422)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT');

        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk()->assertJsonPath('data.status', 'APPROVED');

        $payKey = (string) Str::uuid7();
        $pay = ['bank_reference' => 'BDO-2027-0031', 'expected_status' => 'DRAFT']; // stale: the payout is APPROVED
        step($id, 'mark-paid', $this->makerHeaders, $pay, $payKey)->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertJsonPath('errors.current_status.0', 'APPROVED');
        step($id, 'mark-paid', $this->makerHeaders, $pay, $payKey)->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertHeader('Idempotency-Replayed', 'true');
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0031', 'expected_status' => 'APPROVED'], $payKey)->assertStatus(422)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('APPROVED');

        $cancelKey = (string) Str::uuid7();
        $cancel = [...OK_REASON, 'expected_status' => 'DRAFT']; // stale: the payout is APPROVED
        step($id, 'cancel', $this->checkerHeaders, $cancel, $cancelKey)->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertJsonPath('errors.current_status.0', 'APPROVED');
        step($id, 'cancel', $this->checkerHeaders, $cancel, $cancelKey)->assertStatus(409)
            ->assertJsonPath('reason_code', 'payout_status_changed')->assertHeader('Idempotency-Replayed', 'true');
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'APPROVED'], $cancelKey)->assertStatus(422)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('APPROVED')
            ->and(DB::table('audit_logs')->where('action', 'payouts.cancelled')->count())->toBe(0);
    });

    it('needs a fresh step-up for every write', function () {
        ready_doctor($this);
        [, $weak] = admin_session(Role::FinanceOfficer, stepUp: false);
        $id = new_payout($this, 60000);
        po('POST', 'admin/payouts', $weak, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        step($id, 'approve', $weak, OK_REASON)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        step($id, 'mark-paid', $weak, ['bank_reference' => 'BDO-2027-0006'])->assertStatus(401);
        step($id, 'cancel', $weak, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertStatus(401);
        set_account($weak, $this->doctor->id, '9876543210123')->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT')->and(DB::table('doctor_payouts')->count())->toBe(1);
    });
});

describe('who may do what', function () {
    it('lets only Finance write', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        $others = [
            'patient' => session_for(patient_account()), 'doctor' => $this->doctorHeaders, 'admin' => admin_session(Role::Admin)[1],
            'support' => admin_session(Role::SupportAgent)[1], 'medical admin' => admin_session(Role::MedicalAdmin)[1], 'clinic manager' => clinic_with_manager()[2],
            'super admin' => admin_session(Role::SuperAdmin)[1], // owner decision 2026-12-09: payouts.process is not held by SUPER_ADMIN
        ];
        foreach ($others as $who => $headers) {
            po('POST', 'admin/payouts', $headers, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertForbidden();
            foreach (['approve' => OK_REASON, 'mark-paid' => ['bank_reference' => 'BDO-2027-0007'], 'cancel' => [...OK_REASON, 'expected_status' => 'DRAFT']] as $action => $body) {
                step($id, $action, $headers, $body)->assertForbidden();
            }
            set_account($headers, $this->doctor->id, '9876543210123')->assertForbidden();
            verify_account($headers, $this->doctor->id)->assertForbidden();
        }
        expect(DB::table('doctor_payouts')->count())->toBe(1)->and(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT')->and(DB::table('payout_accounts')->count())->toBe(1);
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/admin/payouts', [])->assertUnauthorized();
    });

    it('keeps SUPER_ADMIN out of every payout write but lets it read, and Finance still passes', function () {
        [$superAdmin, $superHeaders] = admin_session(Role::SuperAdmin);
        expect($superAdmin->can('payouts.process'))->toBeFalse()->and($superAdmin->can('payouts.view'))->toBeTrue();
        ready_doctor($this);
        $id = new_payout($this, 60000);

        po_read('admin/payouts', $superHeaders)->assertOk()->assertJsonPath('meta.total', 1);
        po_read("admin/payouts/{$id}", $superHeaders)->assertOk();
        po_read("admin/doctors/{$this->doctor->id}/payout-account", $superHeaders)->assertOk();
        po('POST', 'admin/payouts', $superHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertForbidden();
        step($id, 'approve', $superHeaders, OK_REASON)->assertForbidden();
        step($id, 'cancel', $superHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertForbidden();
        set_account($superHeaders, $this->doctor->id, '9876543210123')->assertForbidden();
        verify_account($superHeaders, $this->doctor->id)->assertForbidden();
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        step($id, 'mark-paid', $superHeaders, ['bank_reference' => 'BDO-2027-0099'])->assertForbidden();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0099'])->assertOk();
        expect(DB::table('doctor_payouts')->count())->toBe(1)->and(DB::table('payout_accounts')->count())->toBe(1);
    });

    it('lets Finance and Admin read all, a doctor only their own, and nobody else', function () {
        ready_doctor($this);
        $mine = new_payout($this, 60000);
        [$other, $otherHeaders] = payout_doctor('Dr. Ben Reyes');
        set_account($this->makerHeaders, $other->id, '9876543210123', 'BPI')->assertOk();
        verify_account($this->checkerHeaders, $other->id)->assertOk();
        earn($other, 90000);
        $theirs = po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $other->id, 'amount' => 70000])->assertCreated()->json('data.id');

        foreach ([$this->makerHeaders, admin_session(Role::Admin)[1]] as $headers) {
            expect(po_read('admin/payouts', $headers)->assertOk()->json('meta.total'))->toBe(2);
            po_read("admin/payouts/{$mine}", $headers)->assertOk();
        }
        $own = po_read('admin/payouts', $this->doctorHeaders)->assertOk();
        expect($own->json('meta.total'))->toBe(1)->and($own->json('data.0.id'))->toBe($mine)->and($own->json('data.0.doctor_profile_id'))->toBe($this->doctor->id);
        po_read("admin/payouts?doctor_profile_id={$other->id}", $this->doctorHeaders)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $mine);
        po_read("admin/payouts/{$mine}", $this->doctorHeaders)->assertOk()->assertJsonPath('data.can_approve', false);
        po_read("admin/payouts/{$theirs}", $this->doctorHeaders)->assertNotFound();
        po_read("admin/payouts/{$mine}", $otherHeaders)->assertNotFound();
        po_read('admin/payouts/'.Str::uuid7(), $this->doctorHeaders)->assertNotFound();
        po_read('admin/payouts', clinic_with_manager()[2])->assertForbidden();
        po_read("admin/payouts/{$mine}", clinic_with_manager('Reyes Clinic')[2])->assertNotFound();
        po_read('admin/payouts', admin_session(Role::SupportAgent)[1])->assertForbidden();
        po_read('admin/payouts', session_for(patient_account()))->assertForbidden();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/admin/payouts')->assertUnauthorized();
        po_read('admin/payouts?status=BOGUS', $this->makerHeaders)->assertStatus(422);
        po_read('admin/payouts?status=PAID', $this->makerHeaders)->assertOk()->assertJsonPath('meta.total', 0);
    });

    it('shows a doctor their payout without Finance notes or staff identities, and never the account number', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        step($id, 'approve', $this->checkerHeaders, ['reason' => 'Internal note for finance only'])->assertOk();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0008'])->assertOk();
        $own = po_read("admin/payouts/{$id}", $this->doctorHeaders)->assertOk();
        expect($own->json('data.status'))->toBe('PAID')->and($own->json('data.bank_reference'))->toBe('BDO-2027-0008')->and($own->json('data.account.last4'))->toBe('8901')
            ->and($own->json('data.approval_note'))->toBeNull()->and($own->json('data.created_by'))->toBeNull()->and($own->json('data.approved_by'))->toBeNull()
            ->and($own->getContent())->not->toContain('Internal note')->not->toContain(PAYOUT_ACCOUNT_NUMBER);
        $finance = po_read("admin/payouts/{$id}", $this->makerHeaders)->assertOk();
        expect($finance->json('data.approval_note'))->toBe('Internal note for finance only')->and($finance->json('data.created_by'))->toBe($this->maker->id);
    });
});

describe('PostgreSQL backstops', function () {
    it('refuses a self-approval, a changed amount, a paid payout without its reference, and a payout that moves after it is final', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        $db = fn (array $set) => refused(fn () => DB::table('doctor_payouts')->where('id', $id)->update($set));
        expect($db(['status' => 'APPROVED', 'approved_by' => $this->maker->id, 'approved_at' => now()]))->toThrow(QueryException::class, 'doctor_payouts_maker_checker')
            ->and($db(['net_amount' => 1000000]))->toThrow(QueryException::class)
            ->and($db(['status' => 'PAID', 'paid_by' => $this->checker->id, 'paid_at' => now()]))->toThrow(QueryException::class)
            ->and($db(['status' => 'APPROVED']))->toThrow(QueryException::class)
            ->and(refused(fn () => DB::table('doctor_payouts')->where('id', $id)->delete()))->toThrow(QueryException::class);
        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertOk();
        expect($db(['status' => 'DRAFT']))->toThrow(QueryException::class, 'is final');
    });

    it('allows one reserve, one settlement and one release per payout, and balanced postings only', function () {
        ready_doctor($this);
        $id = new_payout($this, 60000);
        $reserve = (string) DB::table('payment_transactions')->where('doctor_payout_id', $id)->value('id');
        $row = fn (string $type, ?string $payment = null) => [
            'id' => (string) Str::uuid7(), 'transaction_type' => $type, 'payment_id' => $payment, 'doctor_payout_id' => $id, 'amount' => 100, 'currency' => 'PHP', 'occurred_at' => now(),
        ];
        $payment = (string) DB::table('payments')->value('id');
        expect(refused(fn () => DB::table('payment_transactions')->insert($row('PAYOUT'))))->toThrow(QueryException::class, 'uq_one_payout_reserve')
            ->and(refused(fn () => DB::table('payment_transactions')->insert($row('PAYOUT_SETTLEMENT', $payment))))->toThrow(QueryException::class, 'payment_transactions_payout_check')
            ->and(refused(fn () => DB::table('payment_transactions')->insert([...$row('COMMISSION'), 'payment_id' => $payment])))->toThrow(QueryException::class, 'payment_transactions_payout_check')
            ->and(DB::table('payment_transactions')->where('id', $reserve)->count())->toBe(1);
        // A transaction with no lines is refused when its transaction commits.
        expect(function () use ($row) {
            DB::transaction(function () use ($row) {
                DB::table('payment_transactions')->insert([...$row('PAYOUT_SETTLEMENT'), 'amount' => 60000]);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            });
        })->toThrow(QueryException::class, 'not balanced');
    });

    it('keeps the ledger balanced and conserved through a whole payout life', function () {
        ready_doctor($this, 120000);
        $paid = new_payout($this, 60000);
        $cancelled = new_payout($this, 60000);
        step($paid, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        step($paid, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0009'])->assertOk();
        step($cancelled, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertOk();

        $total = DB::table('financial_ledger')->selectRaw("SUM(CASE WHEN direction = 'D' THEN amount ELSE 0 END) AS d, SUM(CASE WHEN direction = 'C' THEN amount ELSE 0 END) AS c")->first();
        expect((int) $total->d)->toBe((int) $total->c)
            ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(60000)   // earned 120000, paid 60000
            ->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(0)
            ->and(account_balance('GATEWAY_CLEARING'))->toBe(-60000) // captured 120000 in (D), 60000 out (C): 60000 still held
            ->and(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(60000);
    });
});

describe('account verification (a second person)', function () {
    function pending_account(object $test): string
    {
        return set_account($test->makerHeaders, $test->doctor->id)->assertOk()->assertJsonPath('data.verification_status', 'PENDING')->json('data.id');
    }

    it('makes a new account PENDING and refuses create, approve and mark-paid until a different finance user verifies it', function () {
        $account = pending_account($this);
        earn($this->doctor, 200000);
        $read = po_read("admin/doctors/{$this->doctor->id}/payout-account", $this->checkerHeaders)->assertOk();
        expect($read->json('data.account.verification_status'))->toBe('PENDING')->and($read->json('data.account.set_by'))->toBe($this->maker->id)
            ->and($read->json('data.account.verified_by'))->toBeNull()->and($read->json('data.account.verified_at'))->toBeNull()
            ->and($read->json('data.account.last4'))->toBe('8901')->and($read->json('data.account.account_name'))->toBe('Ana Santos')
            ->and($read->getContent())->not->toContain(PAYOUT_ACCOUNT_NUMBER);
        $refusal = po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_unverified');
        expect($refusal->json('message'))->toContain('has not been verified')->and(DB::table('doctor_payouts')->count())->toBe(0);

        // The service itself still refuses an unverified account (the database refuses a payout row that names one, below).
        expect(fn () => app(PayoutAccounts::class)->assertVerified(PayoutAccount::query()->findOrFail($account)))->toThrow(PayoutRefused::class, 'has not been verified');
        $after = verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();
        expect(fn () => app(PayoutAccounts::class)->assertVerified(PayoutAccount::query()->findOrFail($account)))->not->toThrow(PayoutRefused::class)
            ->and($after->json('data.verification_status'))->toBe('VERIFIED');
    });

    it('lets a different finance user verify it, shows who and when, and then payouts work', function () {
        $account = pending_account($this);
        earn($this->doctor, 100000);
        $response = verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk()
            ->assertJsonPath('data.verification_status', 'VERIFIED')->assertJsonPath('data.verified_by', $this->checker->id)->assertJsonPath('data.set_by', $this->maker->id)
            ->assertJsonPath('data.last4', '8901')->assertJsonPath('data.account_name', 'Ana Santos');
        expect($response->getContent())->not->toContain(PAYOUT_ACCOUNT_NUMBER)->and($response->json('data.verified_at'))->toMatch('/^2027-03-03T\d{2}:\d{2}:\d{2}Z$/');
        po_read("admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders)->assertOk()->assertJsonPath('data.account.verification_status', 'VERIFIED');

        $audit = DB::table('audit_logs')->where('action', 'payouts.account_verified')->first();
        expect($audit->subject_id)->toBe($account)->and($audit->changes)->toContain('8901')->and($audit->changes)->not->toContain(PAYOUT_ACCOUNT_NUMBER);
        $id = new_payout($this, 60000);
        step($id, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();
        step($id, 'mark-paid', $this->makerHeaders, ['bank_reference' => 'BDO-2027-0041'])->assertOk();
    });

    it('refuses the person who set the account, the doctor, a clinic colleague of the doctor, and anyone without payouts.process', function () {
        $account = pending_account($this);
        verify_account($this->makerHeaders, $this->doctor->id, $account)->assertForbidden();
        $service = app(PayoutAccounts::class);
        expect(fn () => $service->verify($this->doctor->id, $account, $this->doctor->user, 'Checked the details'))->toThrow(HttpException::class, 'your own payout account');

        $location = (string) DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->value('clinic_location_id');
        $clinic = (string) DB::table('clinic_locations')->where('id', $location)->value('clinic_id');
        [$member, $memberHeaders] = admin_session(Role::FinanceOfficer);
        DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $clinic, 'clinic_location_id' => null, 'user_id' => $member->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        verify_account($memberHeaders, $this->doctor->id, $account)->assertForbidden();

        $others = ['patient' => session_for(patient_account()), 'doctor' => $this->doctorHeaders, 'admin' => admin_session(Role::Admin)[1], 'support' => admin_session(Role::SupportAgent)[1], 'clinic manager' => clinic_with_manager()[2]];
        foreach ($others as $headers) {
            verify_account($headers, $this->doctor->id, $account)->assertForbidden();
        }
        [, $weak] = admin_session(Role::FinanceOfficer, stepUp: false);
        verify_account($weak, $this->doctor->id, $account)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/admin/doctors/{$this->doctor->id}/payout-account/verify", [])->assertUnauthorized();
        expect(DB::table('payout_accounts')->whereNotNull('verified_at')->count())->toBe(0)->and(DB::table('audit_logs')->where('action', 'payouts.account_verified')->count())->toBe(0);
    });

    it('validates the body, and says not found for an unknown doctor or a doctor with no account', function () {
        po('POST', "admin/doctors/{$this->doctor->id}/payout-account/verify", $this->checkerHeaders, ['account_id' => (string) Str::uuid7(), 'reason' => 'Checked the details'])->assertStatus(409)->assertJsonPath('reason_code', 'no_payout_account');
        pending_account($this);
        po('POST', "admin/doctors/{$this->doctor->id}/payout-account/verify", $this->checkerHeaders, ['account_id' => 'nope', 'reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['account_id', 'reason'], 'errors');
        verify_account($this->checkerHeaders, (string) Str::uuid7(), (string) Str::uuid7())->assertNotFound();
    });

    it('verifies nothing when the account changed after the verifier read it, and the new account is PENDING again', function () {
        $seen = pending_account($this);
        set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk(); // changed after the verifier looked
        $stale = verify_account($this->checkerHeaders, $this->doctor->id, $seen)->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_changed');
        expect($stale->json('message'))->toContain('changed since you looked')->and(DB::table('payout_accounts')->whereNotNull('verified_at')->count())->toBe(0);
        $new = (string) DB::table('payout_accounts')->where('status', 'ACTIVE')->value('id');
        verify_account($this->checkerHeaders, $this->doctor->id, $new)->assertOk()->assertJsonPath('data.last4', '0123');
    });

    it('makes a changed verified account a new PENDING one, and the old one is no longer payable', function () {
        ready_doctor($this, 200000);
        $old = (string) DB::table('payout_accounts')->where('status', 'ACTIVE')->value('id');
        $draft = new_payout($this, 60000); // to the old, verified account
        set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk();
        $new = DB::table('payout_accounts')->where('status', 'ACTIVE')->first();
        expect($new->id)->not->toBe($old)->and($new->verified_at)->toBeNull()->and($new->verified_by)->toBeNull()
            ->and(DB::table('payout_accounts')->where('id', $old)->value('status'))->toBe('RETIRED');
        po_read("admin/doctors/{$this->doctor->id}/payout-account", $this->checkerHeaders)->assertOk()->assertJsonPath('data.account.verification_status', 'PENDING')->assertJsonPath('data.account.last4', '0123');
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_unverified');
        step($draft, 'approve', $this->checkerHeaders, OK_REASON)->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_changed'); // the retired account stops being payable
    });

    it('replays a verification with the same Idempotency-Key, and a second verification of the same account changes nothing', function () {
        $account = pending_account($this);
        $key = (string) Str::uuid7();
        $first = verify_account($this->checkerHeaders, $this->doctor->id, $account, $key)->assertOk();
        $replay = verify_account($this->checkerHeaders, $this->doctor->id, $account, $key)->assertOk();
        expect($replay->json('data.verified_at'))->toBe($first->json('data.verified_at'));
        [, $third] = [null, admin_session(Role::FinanceOfficer)[1]];
        verify_account($third, $this->doctor->id, $account)->assertOk()->assertJsonPath('data.verified_by', $this->checker->id); // already verified: the first verifier stays
        expect(DB::table('audit_logs')->where('action', 'payouts.account_verified')->count())->toBe(1)
            ->and(DB::table('notifications')->where('type', 'payouts.account_verified')->count())->toBe(1);
    });

    it('does not replay a stored verification for an account that has since changed', function () {
        $old = pending_account($this);
        $key = (string) Str::uuid7();
        verify_account($this->checkerHeaders, $this->doctor->id, $old, $key)->assertOk()->assertJsonPath('data.verification_status', 'VERIFIED');
        verify_account($this->checkerHeaders, $this->doctor->id, $old, $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true'); // unchanged: still the same answer
        $new = set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk()->json('data.id');

        $replay = verify_account($this->checkerHeaders, $this->doctor->id, $old, $key)->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_changed');
        expect($replay->headers->has('Idempotency-Replayed'))->toBeFalse()->and(DB::table('payout_accounts')->where('id', $new)->value('verified_at'))->toBeNull();
        verify_account($this->checkerHeaders, $this->doctor->id, $new)->assertOk()->assertJsonPath('data.id', $new)->assertJsonPath('data.last4', '0123');
    });

    it('accepts an upper-case account id', function () {
        $account = pending_account($this);
        verify_account($this->checkerHeaders, $this->doctor->id, strtoupper($account))->assertOk()->assertJsonPath('data.id', $account)->assertJsonPath('data.verification_status', 'VERIFIED');
    });

    it('makes PostgreSQL refuse a payout that names an unverified account', function () {
        $account = pending_account($this);
        $row = fn (string $status, array $more = []) => ['id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'payout_account_id' => $account, 'net_amount' => 60000, 'currency' => 'PHP',
            'status' => $status, 'created_by' => $this->maker->id, 'created_at' => now(), 'updated_at' => now(), ...$more];
        expect(refused(fn () => DB::table('doctor_payouts')->insert($row('DRAFT'))))->toThrow(QueryException::class, 'not verified');

        verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();
        $id = (string) Str::uuid7();
        DB::table('doctor_payouts')->insert($row('DRAFT', ['id' => $id]));
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('DRAFT');

        DB::table('doctor_payouts')->where('id', $id)->update(['status' => 'APPROVED', 'approved_by' => $this->checker->id, 'approved_at' => now()]); // a verified account moves on
        expect(DB::table('doctor_payouts')->where('id', $id)->value('status'))->toBe('APPROVED');
    });

    it('cannot be cleared or given to the setter, even by SQL', function () {
        $account = pending_account($this);
        expect($this->maker->id)->not->toBe($this->checker->id);
        expect(refused(fn () => DB::table('payout_accounts')->where('id', $account)->update(['verified_at' => now(), 'verified_by' => $this->maker->id])))->toThrow(QueryException::class, 'payout_accounts_verification_check')
            ->and(refused(fn () => DB::table('payout_accounts')->where('id', $account)->update(['verified_at' => now()])))->toThrow(QueryException::class, 'payout_accounts_verification_check');
        verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();
        expect(refused(fn () => DB::table('payout_accounts')->where('id', $account)->update(['verified_at' => null, 'verified_by' => null])))->toThrow(QueryException::class, 'cannot change')
            ->and(refused(fn () => DB::table('payout_accounts')->where('id', $account)->update(['verified_by' => $this->maker->id])))->toThrow(QueryException::class);
    });
});

describe('payout account notices to the doctor', function () {
    it('tells the doctor when the account is set and when it is verified, with the last four digits only', function () {
        $account = set_account($this->makerHeaders, $this->doctor->id)->assertOk()->json('data.id');
        verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();

        $rows = DB::table('notifications')->where('notifiable_id', $this->doctor->user_id)->whereIn('type', ['payouts.account_changed', 'payouts.account_verified'])->orderBy('created_at')->orderBy('type')->get();
        expect($rows)->toHaveCount(2);
        foreach ($rows as $row) {
            $text = $row->data;
            expect($text)->toContain('8901')->toContain('contact support')->not->toContain(PAYOUT_ACCOUNT_NUMBER)->not->toContain('0012345678')->not->toContain('Ana Santos');
            expect(json_decode($text, true))->toHaveKeys(['title', 'body', 'doctor_profile_id', 'payout_account_id']);
        }
        // The doctor is also pushed (M-1), with generic text only: the in-app text keeps the last four, the lock screen gets no digits or name.
        expect(DB::table('notification_deliveries')->whereIn('notification_id', $rows->pluck('id'))->where('channel', 'PUSH')->count())->toBe(2);
        foreach ($rows as $row) {
            $data = json_decode($row->data, true);
            expect($data['push_title'])->toBe(PayoutNotices::PUSH_TITLE)->and($data['push_body'])->toBe(PayoutNotices::PUSH_BODY)
                ->and($data['push_body'])->not->toMatch('/\d/')->not->toContain('Ana')->not->toContain('BDO');
        }
        // Only the doctor is told, and the same number again changes nothing and says nothing more.
        expect(DB::table('notifications')->where('notifiable_id', '<>', $this->doctor->user_id)->whereIn('type', ['payouts.account_changed', 'payouts.account_verified'])->count())->toBe(0);
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        expect(DB::table('notifications')->where('type', 'payouts.account_changed')->count())->toBe(1);
    });

    it('tells the doctor again when a verified account is changed', function () {
        ready_doctor($this);
        set_account($this->makerHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertOk();
        $last = DB::table('notifications')->where('type', 'payouts.account_changed')->orderByDesc('created_at')->orderByDesc('id')->first();
        expect(DB::table('notifications')->where('type', 'payouts.account_changed')->count())->toBe(2)->and($last->data)->toContain('0123')->not->toContain('9876543210123');
    });

    it('pushes the doctor a generic text for both events, never the digits or the holder name', function () {
        $sent = payout_push_gateway();
        payout_device($this->doctor->user, 'tok-doctor');
        $account = set_account($this->makerHeaders, $this->doctor->id)->assertOk()->json('data.id');
        verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();
        run_queued_pushes();

        expect($sent->calls)->toHaveCount(2);
        foreach ($sent->calls as $call) {
            expect($call['title'])->toBe(PayoutNotices::PUSH_TITLE)->and($call['body'])->toBe(PayoutNotices::PUSH_BODY)->and($call['tokens'])->toBe(['tok-doctor'])
                ->and($call['title'].$call['body'])->not->toMatch('/\d/')->not->toContain('Ana')->not->toContain('Santos')->not->toContain('BDO');
        }
        expect(DB::table('notification_deliveries')->where('channel', 'PUSH')->pluck('status')->all())->toBe(['SENT', 'SENT'])
            ->and(DB::table('notifications')->where('type', 'payouts.account_changed')->value('data'))->toContain('8901'); // the in-app notice keeps the last four
    });

    it('does not undo, block or leak when the push fails', function () {
        Queue::fake([SendPushNotification::class]);
        $sent = payout_push_gateway(true);
        payout_device($this->doctor->user, 'tok-doctor');
        $response = set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id, $response->json('data.id'))->assertOk()->assertJsonPath('data.verification_status', 'VERIFIED');
        Queue::assertPushed(SendPushNotification::class, 2);

        foreach (DB::table('notifications')->whereIn('type', ['payouts.account_changed', 'payouts.account_verified'])->pluck('id') as $id) {
            expect(fn () => (new SendPushNotification((string) $id))->handle(app(PushGateway::class)))->toThrow(RuntimeException::class);
        }
        expect($sent->calls)->toHaveCount(2)
            ->and(DB::table('payout_accounts')->whereNotNull('verified_at')->count())->toBe(1)
            ->and(DB::table('notifications')->whereIn('type', ['payouts.account_changed', 'payouts.account_verified'])->count())->toBe(2)
            ->and(DB::table('notification_deliveries')->where('channel', 'PUSH')->pluck('status')->all())->toBe(['QUEUED', 'QUEUED']) // retried by the queue
            ->and($response->getContent())->not->toContain('push down');
    });

    it('does not push, or notify, anyone but the doctor, and a verify that changes nothing sends nothing more', function () {
        $sent = payout_push_gateway();
        payout_device($this->maker, 'tok-maker');
        $account = set_account($this->makerHeaders, $this->doctor->id)->assertOk()->json('data.id');
        verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id, $account)->assertOk();
        run_queued_pushes();
        expect($sent->calls)->toHaveCount(0)->and(DB::table('notification_deliveries')->where('channel', 'PUSH')->count())->toBe(2);
    });

    it('does not undo, block or leak when the notice cannot be sent', function () {
        $failing = new class implements SendsNotifications
        {
            public function notify(string $userId, string $type, string $title, string $body, array $data = [], bool $push = true): string
            {
                DB::statement('SELECT 1 FROM table_that_does_not_exist'); // a database error: the savepoint must contain it
                throw new RuntimeException("boom {$body}");
            }
        };
        app()->instance(SendsNotifications::class, $failing);
        app()->forgetInstance(PayoutNotices::class);
        app()->forgetInstance(PayoutAccounts::class);
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = json_encode([$event->message, $event->context]);
        });

        $response = set_account($this->makerHeaders, $this->doctor->id)->assertOk()->assertJsonPath('data.verification_status', 'PENDING');
        verify_account($this->checkerHeaders, $this->doctor->id, $response->json('data.id'))->assertOk()->assertJsonPath('data.verification_status', 'VERIFIED');

        expect(DB::table('payout_accounts')->whereNotNull('verified_at')->count())->toBe(1)->and(DB::table('audit_logs')->whereIn('action', ['payouts.account_set', 'payouts.account_verified'])->count())->toBe(2)
            ->and(DB::table('notifications')->whereIn('type', ['payouts.account_changed', 'payouts.account_verified'])->count())->toBe(0)
            ->and($response->getContent())->not->toContain('boom');
        $all = implode(' ', $logged);
        expect($all)->toContain('Payout account notice not sent')->not->toContain(PAYOUT_ACCOUNT_NUMBER)->not->toContain('8901')->not->toContain('boom');
    });
});

describe('account changes', function () {
    it('treats the same number with another holder name or method as a change, never silently ignoring it', function () {
        config(['payouts.account_change_hold_hours' => 24]);
        $first = set_account($this->makerHeaders, $this->doctor->id)->assertOk()->json('data.id');
        $body = ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana Santos', 'account_number' => PAYOUT_ACCOUNT_NUMBER, 'reason' => 'Name corrected'];

        po('PUT', "admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders, $body)->assertOk()->assertJsonPath('data.id', $first); // identical: nothing changes
        $renamed = po('PUT', "admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders, [...$body, 'account_name' => 'Ana M. Santos'])->assertOk();
        $ewallet = po('PUT', "admin/doctors/{$this->doctor->id}/payout-account", $this->makerHeaders, [...$body, 'method' => 'EWALLET', 'bank_code' => 'BDO', 'account_name' => 'Ana M. Santos'])->assertOk();

        expect($renamed->json('data.id'))->not->toBe($first)->and($ewallet->json('data.id'))->not->toBe($renamed->json('data.id'))
            ->and(DB::table('payout_accounts')->where('status', 'ACTIVE')->count())->toBe(1)->and(DB::table('payout_accounts')->where('status', 'RETIRED')->count())->toBe(2)
            ->and(DB::table('audit_logs')->where('action', 'payouts.account_set')->count())->toBe(3)
            ->and((string) DB::table('payout_accounts')->where('status', 'ACTIVE')->value('method'))->toBe('EWALLET');
        // The change starts a new verification and restarts the hold, so nothing is paid to it at once.
        earn($this->doctor, 100000);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_unverified');
        verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertStatus(409)->assertJsonPath('reason_code', 'payout_account_recent');
    });

    it('still matches a number stored under a previous application key', function () {
        $service = app(PayoutAccounts::class);
        $old = (string) config('app.key');
        $details = ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana Santos', 'account_number' => PAYOUT_ACCOUNT_NUMBER];
        $stored = $service->set($this->doctor->id, $details, $this->maker, 'Verified against the letter');
        [$other] = payout_doctor('Dr. Ben Reyes');

        config(['app.key' => 'base64:'.base64_encode(str_repeat('n', 32)), 'app.previous_keys' => [$old]]); // a rotation, with the old key kept
        expect(PayoutAccounts::hashOf('BDO', PAYOUT_ACCOUNT_NUMBER))->not->toBe($stored->account_number_hash)
            ->and(PayoutAccounts::hashesOf('BDO', PAYOUT_ACCOUNT_NUMBER))->toContain($stored->account_number_hash);
        expect($service->set($this->doctor->id, $details, $this->maker, 'Same again')->id)->toBe($stored->id) // not retired and re-created
            ->and(DB::table('payout_accounts')->count())->toBe(1);
        expect(fn () => $service->set($other->id, $details, $this->maker, 'Another doctor'))->toThrow(PayoutRefused::class); // still one active holder

        config(['app.previous_keys' => []]); // the failure the previous key prevents
        $service->set($other->id, $details, $this->maker, 'Another doctor');
        expect(DB::table('payout_accounts')->where('status', 'ACTIVE')->count())->toBe(2);
    });

    it('keeps a clinic member of the doctor from creating, approving, paying or changing the account, by the relationship alone', function () {
        ready_doctor($this, 300000);
        $location = (string) DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->value('clinic_location_id');
        $clinic = (string) DB::table('clinic_locations')->where('id', $location)->value('clinic_id');
        $draft = new_payout($this, 60000);
        $approved = new_payout($this, 50000);
        step($approved, 'approve', $this->checkerHeaders, OK_REASON)->assertOk();

        [$member, $memberHeaders] = admin_session(Role::FinanceOfficer);
        DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $clinic, 'clinic_location_id' => null, 'user_id' => $member->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // No clinic role and no clinic permission: the membership row is enough.
        po('POST', 'admin/payouts', $memberHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertForbidden();
        step($draft, 'approve', $memberHeaders, OK_REASON)->assertForbidden();
        step($approved, 'mark-paid', $memberHeaders, ['bank_reference' => 'BDO-2027-0030'])->assertForbidden();
        set_account($memberHeaders, $this->doctor->id, '9876543210123', 'BPI')->assertForbidden();

        DB::table('clinic_members')->where('user_id', $member->id)->update(['status' => 'REMOVED', 'removed_at' => now()]);
        step($draft, 'approve', $memberHeaders, OK_REASON)->assertOk(); // no longer a member
    });

    it('does not bar a Finance Officer who is a member of another clinic or location, or whose doctor assignment ended', function () {
        ready_doctor($this);
        $location = (string) DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->value('clinic_location_id');
        $clinic = (string) DB::table('clinic_locations')->where('id', $location)->value('clinic_id');
        $otherLocation = directory_clinic('Elsewhere Clinic');
        $sibling = (string) Str::uuid7();
        DB::table('clinic_locations')->insert(['id' => $sibling, 'clinic_id' => $clinic, 'name' => 'Second branch', 'address_line1' => '1 Rizal St', 'city' => 'Makati', 'timezone' => 'Asia/Manila', 'created_at' => now(), 'updated_at' => now()]);
        [$member] = admin_session(Role::FinanceOfficer);
        $row = fn (string $clinicId, ?string $locationId) => ['id' => (string) Str::uuid7(), 'clinic_id' => $clinicId, 'clinic_location_id' => $locationId, 'user_id' => $member->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        $conflicts = app(PayoutConflicts::class);

        DB::table('clinic_members')->insert($row((string) DB::table('clinic_locations')->where('id', $otherLocation->id)->value('clinic_id'), null));
        DB::table('clinic_members')->insert($row($clinic, $sibling));
        expect($conflicts->involved($member, $this->doctor->id))->toBeFalse(); // another clinic; another location of the same clinic

        DB::table('clinic_members')->insert($row($clinic, $location));
        expect($conflicts->involved($member, $this->doctor->id))->toBeTrue();
        DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->update(['status' => 'ENDED', 'effective_until' => now()]);
        expect($conflicts->involved($member, $this->doctor->id))->toBeFalse();
    });
});

describe('idempotency across key changes', function () {
    /** The material the middleware hashes for a request: method, path and the body with its keys sorted. */
    function idem_material(string $method, string $path, array $body): string
    {
        $sort = function (array $data) use (&$sort): array {
            ksort($data);

            return array_map(fn ($v) => is_array($v) ? $sort($v) : $v, $data);
        };

        return $method.'|'.$path.'|'.json_encode($sort($body));
    }

    it('replays a response stored under the plain SHA-256 written before the hash was keyed', function () { // TODO(2026-12-12): delete with the fallback
        ready_doctor($this);
        $key = (string) Str::uuid7();
        $body = ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000];
        $first = po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertCreated();
        DB::table('idempotency_keys')->where('key', $key)->update(['request_hash' => hash('sha256', idem_material('POST', 'api/v1/admin/payouts', $body))]);

        $replay = po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        expect($replay->json('data.id'))->toBe($first->json('data.id'))->and(DB::table('doctor_payouts')->count())->toBe(1);
        po('POST', 'admin/payouts', $this->makerHeaders, [...$body, 'amount' => 50000], $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED'); // a legacy row still catches a changed body
    });

    it('replays a response stored under a previous application key, and still rejects a changed body', function () {
        ready_doctor($this);
        $old = (string) config('app.key');
        $key = (string) Str::uuid7();
        $body = ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000];
        $first = po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertCreated();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('n', 32)), 'app.previous_keys' => [$old]]);
        $replay = po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        expect($replay->json('data.id'))->toBe($first->json('data.id'))->and(DB::table('doctor_payouts')->count())->toBe(1);
        po('POST', 'admin/payouts', $this->makerHeaders, [...$body, 'amount' => 50000], $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

        config(['app.previous_keys' => []]); // without the old key the stored hash can no longer be recognised
        po('POST', 'admin/payouts', $this->makerHeaders, $body, $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    });
});

describe('kept money (HAG-86): the doctor keeps it after a cancellation or a no-show', function () {
    it('pays a late cancellation with no refund, only after the hold counted from the cancellation', function () {
        $late = earn($this->doctor, 30000, 'CONFIRMED');
        end_appointment($late['appointment'], 'CANCELLED', CarbonImmutable::now()->subDays(2), 'NONE'); // inside the 3-day hold
        $old = earn($this->doctor, 20000, 'CONFIRMED');
        end_appointment($old['appointment'], 'CANCELLED', CarbonImmutable::now()->subDays(4), 'NONE');

        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 20000, 'completed' => 0, 'kept' => 20000]);

        $this->travelTo(CarbonImmutable::now()->addDay()->addMinute()); // the first one passes its hold three days after it was cancelled
        [, $maker] = admin_session(Role::FinanceOfficer);
        expect(withdrawable_parts($maker, $this->doctor->id))->toBe(['amount' => 50000, 'completed' => 0, 'kept' => 50000]);
    });

    it('pays a no-show after the hold counted from the no-show time, and never a booking that is still open', function () {
        $recent = earn($this->doctor, 15000, 'CONFIRMED');
        end_appointment($recent['appointment'], 'NO_SHOW', CarbonImmutable::now()->subDays(2));
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0);

        $missed = earn($this->doctor, 40000, 'CONFIRMED');
        end_appointment($missed['appointment'], 'NO_SHOW', CarbonImmutable::now()->subDays(4));
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 40000, 'completed' => 0, 'kept' => 40000]);
        earn($this->doctor, 10000, 'CHECKED_IN');
        earn($this->doctor, 10000, 'INTERRUPTED');
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000);
    });

    it('holds kept money back while a refund is open, and pays it when the refund is rejected', function () {
        $case = earn($this->doctor, 60000, 'CONFIRMED');
        end_appointment($case['appointment'], 'CANCELLED', CarbonImmutable::now()->subDays(10), 'FULL');
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0); // entitled to a refund that was never opened: held, not kept

        $refund = open_refund($case['payment']);
        foreach (['REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED'] as $status) {
            DB::table('refunds')->where('id', $refund)->delete();
            $refund = open_refund($case['payment'], $status);
            expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0);
        }
        DB::table('refunds')->where('id', $refund)->delete();
        open_refund($case['payment'], 'REJECTED');
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 60000, 'completed' => 0, 'kept' => 60000]);
    });

    it('holds an open refund on a no-show the same way, and a refund decided on a non-entitled booking does not matter', function () {
        $missed = earn($this->doctor, 40000, 'CONFIRMED');
        end_appointment($missed['appointment'], 'NO_SHOW', CarbonImmutable::now()->subDays(10), 'PARTIAL');
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0);
        open_refund($missed['payment'], 'REJECTED');
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000);

        $other = earn($this->doctor, 30000, 'CONFIRMED');
        end_appointment($other['appointment'], 'CANCELLED', CarbonImmutable::now()->subDays(10), 'NONE');
        $refund = open_refund($other['payment'], 'APPROVED'); // a manual refund on a booking with no entitlement still holds the money
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(40000);
        DB::table('refunds')->where('id', $refund)->update(['status' => 'SUCCEEDED']);
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(70000);
    });

    it('does not let a service-issue or admin refund release money that is held for a cancellation refund (review m-1)', function () {
        $case = earn($this->doctor, 60000, 'CONFIRMED');
        end_appointment($case['appointment'], 'CANCELLED', CarbonImmutable::now()->subDays(10), 'FULL'); // entitled, no cancellation refund yet
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0);

        foreach (['SERVICE_ISSUE', 'ADMIN'] as $reason) {
            foreach (['SUCCEEDED', 'REJECTED'] as $status) {
                $refund = open_refund($case['payment'], $status, $reason);
                expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(0, "{$reason} {$status} refund must not unlock the payment");
                DB::table('refunds')->where('id', $refund)->delete();
            }
        }

        open_refund($case['payment'], 'REJECTED', 'DOCTOR_CANCELLATION'); // a decided cancellation refund does
        expect(withdrawable($this->makerHeaders, $this->doctor->id))->toBe(60000);
    });

    it('pays money exactly at the hold, and not a moment before (inclusive 72 hours)', function () {
        $at = CarbonImmutable::now()->subDays(3); // the frozen clock: exactly 72 hours ago
        earn($this->doctor, 10000, completedAt: $at);
        $keptCancel = earn($this->doctor, 20000, 'CONFIRMED');
        end_appointment($keptCancel['appointment'], 'CANCELLED', $at, 'NONE');
        $keptNoShow = earn($this->doctor, 30000, 'CONFIRMED');
        end_appointment($keptNoShow['appointment'], 'NO_SHOW', $at);
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 60000, 'completed' => 10000, 'kept' => 50000]);

        // The history is append-only, so the same three cases are built again one second inside the hold: none of them is payable yet.
        $later = $at->addSecond();
        earn($this->doctor, 10000, completedAt: $later);
        $c = earn($this->doctor, 20000, 'CONFIRMED');
        end_appointment($c['appointment'], 'CANCELLED', $later, 'NONE');
        $n = earn($this->doctor, 30000, 'CONFIRMED');
        end_appointment($n['appointment'], 'NO_SHOW', $later);
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 60000, 'completed' => 10000, 'kept' => 50000]);

        $this->travelTo(CarbonImmutable::now()->addSeconds(2)); // two seconds on: the hold of the later three has now passed too
        [, $maker] = admin_session(Role::FinanceOfficer);
        expect(withdrawable_parts($maker, $this->doctor->id))->toBe(['amount' => 120000, 'completed' => 20000, 'kept' => 100000]);
    });

    it('counts completed and kept money once each, and a payout draws from the sum without ever exceeding the ledger', function () {
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
        earn($this->doctor, 100000, commission: 4000);
        $kept = earn($this->doctor, 50000, 'CONFIRMED', commission: 2000);
        end_appointment($kept['appointment'], 'CANCELLED', CarbonImmutable::now()->subDays(5), 'NONE');
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 144000, 'completed' => 96000, 'kept' => 48000])
            ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(144000);

        new_payout($this, 90000); // 96,000 completed: it takes 90,000 of the completed part first
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 54000, 'completed' => 6000, 'kept' => 48000])
            ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(54000);
        po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 54001])->assertStatus(422)->assertJsonPath('reason_code', 'exceeds_withdrawable');

        new_payout($this, 54000); // draws the rest of the completed part and the kept part
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 0, 'completed' => 0, 'kept' => 0])
            ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(0)
            ->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(144000);
    });

    it('returns a cancelled payout to the part it came from, and shows the parts without changing the amount', function () {
        set_account($this->makerHeaders, $this->doctor->id)->assertOk();
        verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
        earn($this->doctor, 60000);
        $kept = earn($this->doctor, 70000, 'CONFIRMED');
        end_appointment($kept['appointment'], 'NO_SHOW', CarbonImmutable::now()->subDays(5));
        $id = new_payout($this, 90000);
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 40000, 'completed' => 0, 'kept' => 40000]);

        step($id, 'cancel', $this->checkerHeaders, [...OK_REASON, 'expected_status' => 'DRAFT'])->assertOk();
        expect(withdrawable_parts($this->makerHeaders, $this->doctor->id))->toBe(['amount' => 130000, 'completed' => 60000, 'kept' => 70000]);
    });
});
