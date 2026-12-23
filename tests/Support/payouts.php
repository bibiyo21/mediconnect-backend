<?php

use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentLedger;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Payout fixtures (increment 6.4). Money is built through the real ledger service, so the postings are the ones capture makes.
 * Synthetic data only: the account numbers below are made up.
 */

const PAYOUT_ACCOUNT_NUMBER = '0012345678901';

/** A doctor with an in-person service and mode at one location. @return array{0: DoctorProfile, 1: array<string, string>, 2: ClinicLocation} */
function payout_doctor(string $name = 'Dr. Ana Santos'): array
{
    $location = directory_clinic($name.' Clinic');
    $doctor = directory_doctor('ACTIVE', $name, $location);
    $user = $doctor->user;
    app(AssignsRoles::class)->assign($user, Role::Doctor);
    $service = (string) DB::table('doctor_services')->where('doctor_profile_id', $doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    DB::table('doctor_service_modes')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);

    return [$doctor, session_for($user->refresh()), $location];
}

/**
 * Money the doctor earned from one appointment: a captured payment and its ledger postings (capture, and commission when given).
 * COMPLETED appointments get a completion record at $completedAt (default: long enough ago to be past the hold).
 *
 * @return array{appointment: string, payment: string}
 */
function earn(DoctorProfile $doctor, int $amount, string $status = 'COMPLETED', ?CarbonImmutable $completedAt = null, int $commission = 0): array
{
    $location = ClinicLocation::query()->firstOrFail();
    $patient = patient_account();
    $patientProfile = (string) PatientProfile::query()->where('user_id', $patient->id)->value('id');
    $service = (string) DB::table('doctor_services')->where('doctor_profile_id', $doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    $mode = (string) DB::table('doctor_service_modes')->where('doctor_profile_id', $doctor->id)->value('id');
    static $n = 0;
    $n++;
    $starts = CarbonImmutable::parse('2027-01-01 09:00', 'UTC')->addDays($n);
    $appointment = (string) Str::uuid7();
    DB::table('appointments')->insert([
        'id' => $appointment, 'reference_code' => strtoupper(Str::random(10)), 'patient_profile_id' => $patientProfile, 'booked_by_user_id' => $patient->id,
        'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'doctor_service_mode_id' => $mode,
        'consultation_type' => 'IN_PERSON', 'starts_at' => $starts, 'ends_at' => $starts->addMinutes(20), 'timezone' => 'Asia/Manila', 'status' => $status,
        'payer_type' => 'SELF_PAY', 'fee_amount' => $amount, 'currency' => 'PHP', 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($status === 'COMPLETED') {
        DB::table('appointment_status_history')->insert([
            'appointment_id' => $appointment, 'from_status' => 'IN_PROGRESS', 'to_status' => 'COMPLETED', 'actor_type' => 'SYSTEM',
            'occurred_at' => $completedAt ?? CarbonImmutable::now()->subDays(30),
        ]);
    }
    $payment = (string) Str::uuid7();
    DB::table('payments')->insert([
        'id' => $payment, 'payable_type' => 'APPOINTMENT', 'payable_id' => $appointment, 'payer_user_id' => $patient->id, 'provider' => 'fake',
        'provider_payment_id' => 'fake_'.Str::random(12), 'method' => 'GCASH', 'amount' => $amount, 'currency' => 'PHP', 'status' => 'PAID',
        'expires_at' => now()->addHour(), 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $model = Payment::query()->findOrFail($payment);
    DB::transaction(function () use ($model, $doctor, $commission) { // one transaction: PostgreSQL checks the balance at commit (tests that do not wrap in one need this)
        app(PaymentLedger::class)->capture($model, $doctor->id);
        app(PaymentLedger::class)->commission($model, $doctor->id, $commission);
    });

    return ['appointment' => $appointment, 'payment' => $payment];
}

/**
 * FIXTURE: ends an appointment made by earn() in a terminal status at $at, with the history row the state machine writes and the refund
 * entitlement it records ('NONE', 'FULL', 'PARTIAL' or null). The real transitions are driven through HTTP in PaymentTest.
 */
function end_appointment(string $appointmentId, string $status, CarbonImmutable $at, ?string $eligibility = 'NONE'): void
{
    DB::table('appointments')->where('id', $appointmentId)->update(['status' => $status, 'refund_eligibility' => $eligibility]);
    DB::table('appointment_status_history')->insert([
        'appointment_id' => $appointmentId, 'from_status' => 'CONFIRMED', 'to_status' => $status, 'actor_type' => 'SYSTEM', 'occurred_at' => $at,
    ]);
}

/** The withdrawable object of the admin read model: amount, completed and kept. @return array{amount: int, completed: int, kept: int} */
function withdrawable_parts(array $headers, string $doctorId): array
{
    $data = po_read("admin/doctors/{$doctorId}/payout-account", $headers)->assertOk()->json('data.withdrawable');

    return ['amount' => $data['amount'], 'completed' => $data['completed'], 'kept' => $data['kept']];
}

/** An open cancellation refund request on a payment, which holds its money back from payouts. */
function open_refund(string $paymentId, string $status = 'REQUESTED', string $reason = 'PATIENT_CANCELLATION'): string
{
    $id = (string) Str::uuid7();
    $staff = (string) DB::table('users')->where('id', '<>', (string) DB::table('payments')->where('id', $paymentId)->value('payer_user_id'))->value('id');
    DB::table('refunds')->insert([
        'id' => $id, 'payment_id' => $paymentId, 'amount' => 1000, 'currency' => 'PHP', 'reason_code' => $reason, 'status' => $status,
        'requested_by' => (string) DB::table('payments')->where('id', $paymentId)->value('payer_user_id'), 'created_at' => now(), 'updated_at' => now(),
        ...($status === 'REJECTED' ? ['rejected_by' => $staff, 'rejected_at' => now()] : []),
        ...(in_array($status, ['APPROVED', 'PROCESSING', 'FAILED', 'SUCCEEDED'], true) ? ['approved_by' => $staff, 'approved_at' => now()] : []),
        ...($status === 'FAILED' ? ['needs_review_at' => now(), 'review_reason' => 'REFUSED'] : []), // a refused refund is always flagged (refunds_failed_check)
    ]);

    return $id;
}

/** A call to the payouts API with a fresh Idempotency-Key unless one is given. */
function po(string $method, string $path, array $headers, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$path, $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function po_read(string $path, array $headers): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/'.$path, $headers);
}

function set_account(array $headers, string $doctorId, string $number = PAYOUT_ACCOUNT_NUMBER, string $bank = 'BDO'): TestResponse
{
    return po('PUT', "admin/doctors/{$doctorId}/payout-account", $headers, ['method' => 'BANK', 'bank_code' => $bank, 'account_name' => 'Ana Santos', 'account_number' => $number, 'reason' => 'Verified against the bank letter'], null);
}

/** A second person verifies the doctor's current account (reads it first, as a verifier would, so the account id is the one they saw). */
function verify_account(array $headers, string $doctorId, ?string $accountId = null, ?string $key = null): TestResponse
{
    $accountId ??= (string) DB::table('payout_accounts')->where('doctor_profile_id', $doctorId)->where('status', 'ACTIVE')->value('id');

    return po('POST', "admin/doctors/{$doctorId}/payout-account/verify", $headers, ['account_id' => $accountId, 'reason' => 'Checked the holder name and last four digits'], $key);
}

function withdrawable(array $headers, string $doctorId): int
{
    return (int) po_read("admin/doctors/{$doctorId}/payout-account", $headers)->assertOk()->json('data.withdrawable.amount');
}

/** "TYPE account direction amount" of every ledger line of payouts (transactions with a doctor_payout_id). @return list<string> */
function payout_lines(): array
{
    return DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')->whereNotNull('t.doctor_payout_id')
        ->orderBy('l.id')->get(['t.transaction_type', 'l.account_type', 'l.direction', 'l.amount'])->map(fn ($r) => "{$r->transaction_type} {$r->account_type} {$r->direction} {$r->amount}")->all();
}

/** Net credit (C minus D) of one account for a doctor. */
function account_balance(string $account, ?string $doctorId = null): int
{
    $query = DB::table('financial_ledger')->where('account_type', $account);
    if ($doctorId !== null) {
        $query->where('account_owner_id', $doctorId);
    }

    return (int) $query->selectRaw("COALESCE(SUM(CASE WHEN direction = 'C' THEN amount ELSE -amount END), 0) AS net")->value('net');
}
