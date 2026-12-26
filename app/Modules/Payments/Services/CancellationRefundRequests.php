<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Jobs\ProcessRefund;
use App\Modules\Payments\Jobs\VerifyPayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns a recorded refund entitlement into one REQUESTED refund. Staff decide it (RefundDecisions). A partial amount is the snapshot
 * percentage of the captured money rounded down to the minor unit; the remainder stays with the doctor (docs/financial-ledger.md).
 */
final class CancellationRefundRequests implements CancellationRefunds
{
    public function __construct(private readonly RecordsAudit $audit, private readonly PayoutCoverage $payouts, private readonly PaymentNotices $notices) {}

    public function returnUnapproved(string $appointmentId): void
    {
        if ($this->holding($appointmentId)->first() === null) {
            return;
        }
        // Lock order of every refund path: the doctor's row (the one payouts take), then the payment.
        $doctor = $this->payouts->doctorOf($this->holding($appointmentId)->firstOrFail()->id);
        if ($doctor !== null) {
            $this->payouts->lockDoctor($doctor);
        }
        $payment = $this->holding($appointmentId)->lockForUpdate()->first();
        if ($payment === null) {
            return;
        }
        $refund = new Refund;
        $refund->forceFill(['payment_id' => $payment->id, 'amount' => $payment->amount, 'currency' => $payment->currency,
            'reason_code' => Refund::NOT_APPROVED, 'status' => 'APPROVED'])->save();
        $this->audit->record('refunds.created', 'refund', $refund->id, ['payment_id' => $payment->id, 'reason' => Refund::NOT_APPROVED, 'status' => 'APPROVED', 'amount' => $refund->amount], system: true);
        $this->notices->returningUnapproved($payment);
        DB::afterCommit(function () use ($refund) {
            ProcessRefund::dispatchOrReport($refund->id);
        });
    }

    public function request(string $appointmentId, RefundEligibility $eligibility, bool $patientSide, ?string $requestedBy, ?int $providerPercent, bool $system = false, ?int $kept = null): void
    {
        $this->open($appointmentId, $eligibility, $patientSide ? 'PATIENT_CANCELLATION' : 'DOCTOR_CANCELLATION', $requestedBy, $providerPercent, $kept, $system);
    }

    public function requestForNoShow(string $appointmentId, RefundEligibility $eligibility, string $requestedBy, int $kept): void
    {
        $this->open($appointmentId, $eligibility, 'PATIENT_NO_SHOW', $requestedBy, null, $kept, false);
    }

    private function open(string $appointmentId, RefundEligibility $eligibility, string $reason, ?string $requestedBy, ?int $providerPercent, ?int $kept, bool $system): void
    {
        if ($eligibility === RefundEligibility::None) {
            return;
        }
        $payment = $this->holding($appointmentId)->first();
        if ($payment === null) {
            return;
        }
        // Lock order of every refund path: the doctor's row (the one payouts take), then the payment. The guard is asked under both.
        $doctor = $this->payouts->doctorOf($payment->id);
        if ($doctor !== null) {
            $this->payouts->lockDoctor($doctor);
        }
        $payment = $this->holding($appointmentId)->lockForUpdate()->first();
        if ($payment === null) {
            return;
        }
        if ($this->payouts->refusal($payment->id) !== null) {
            $this->audit->record('refunds.not_requested', 'payment', $payment->id, ['why' => 'DOCTOR_ALREADY_PAID'], system: $system);
            Log::warning('A refund entitlement needs manual handling: the doctor may already be paid', ['metric' => 'PAYMENT_FAILURES', 'payment_id' => $payment->id]);

            return;
        }
        $amount = $this->amount($payment, $eligibility, $reason !== 'DOCTOR_CANCELLATION', $providerPercent, $kept);
        if (is_string($amount)) {
            $this->audit->record('refunds.not_requested', 'payment', $payment->id, ['why' => $amount], system: $system);
            if ($amount === 'PARTIAL_PERCENT_UNKNOWN') {
                Log::warning('A partial refund entitlement needs manual handling', ['metric' => 'PAYMENT_FAILURES', 'payment_id' => $payment->id]);
            }

            return;
        }
        $refund = new Refund;
        $refund->forceFill(['payment_id' => $payment->id, 'amount' => $amount, 'currency' => $payment->currency,
            'reason_code' => $reason, 'status' => 'REQUESTED', 'requested_by' => $requestedBy])->save();
        $this->audit->record('refunds.requested', 'refund', $refund->id, ['payment_id' => $payment->id, 'reason' => $reason, 'amount' => $refund->amount], system: $system);
    }

    public function wouldRequest(string $appointmentId, RefundEligibility $eligibility, bool $patientSide, ?int $providerPercent, ?int $kept = null): ?array
    {
        $payment = $eligibility === RefundEligibility::None ? null : $this->holding($appointmentId)->first();
        $amount = $payment === null ? null : $this->amount($payment, $eligibility, $patientSide, $providerPercent, $kept);

        return is_int($amount) ? ['amount' => $amount, 'currency' => $payment->currency] : null;
    }

    public function closeOpenPayments(string $appointmentId): void
    {
        // The job reads the booking again: cancelled means cancel at the gateway, and money already taken is returned (D-10a).
        foreach (Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)->whereIn('status', PaymentStatus::open())->pluck('id') as $id) {
            VerifyPayment::dispatch((string) $id, ConfirmedVia::ServerVerify);
        }
    }

    public function openMissing(): int
    {
        $count = fn (): int => DB::table('refunds')->whereIn('reason_code', Refund::CANCELLATION_REASONS)->count();
        $before = $count();
        $rows = DB::table('appointments')->where('status', AppointmentStatus::Cancelled->value)
            ->whereIn('refund_eligibility', [RefundEligibility::Full->value, RefundEligibility::Partial->value])
            ->orderBy('id')->get(['id', 'refund_eligibility', 'cancelled_by_party', 'cancellation_reason', 'policy_snapshot']);
        foreach ($rows as $row) {
            DB::transaction(function () use ($row) {
                $actor = DB::table('appointment_status_history')->where('appointment_id', $row->id)
                    ->where('to_status', AppointmentStatus::Cancelled->value)->value('actor_id');
                $percent = json_decode((string) $row->policy_snapshot, true)['doctor_cancel_refund_percent'] ?? null;
                $this->request((string) $row->id, RefundEligibility::from((string) $row->refund_eligibility),
                    $row->cancelled_by_party === CancellationParty::Patient->value || $row->cancellation_reason === CancellationReason::PatientRequest->value,
                    is_string($actor) ? $actor : null, is_int($percent) ? $percent : null, system: true);
            });
        }

        return $count() - $before;
    }

    /**
     * The payment that holds the booking: captured, with nothing already set aside to return it (an extra payment has its own row).
     *
     * @return Builder<Payment>
     */
    private function holding(string $appointmentId): Builder
    {
        return Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)
            ->where('status', PaymentStatus::Paid->value)
            ->whereNotExists(fn ($q) => $q->from('refunds')->whereColumn('refunds.payment_id', 'payments.id'))
            ->orderBy('created_at')->orderBy('id');
    }

    /** The amount to ask for, or the code for why none is asked (a FULL or PARTIAL entitlement only). */
    private function amount(Payment $payment, RefundEligibility $eligibility, bool $patientSide, ?int $providerPercent, ?int $kept): int|string
    {
        if ($eligibility !== RefundEligibility::Partial) {
            return $payment->amount;
        }
        // Under accepted refund terms (increment 10): everything but what they keep.
        if ($kept !== null) {
            return max(0, $payment->amount - $kept) ?: 'NOTHING_TO_RETURN';
        }
        // Only a provider cancellation has a percentage. Without a usable one in the snapshot, none is invented: a person handles it.
        if ($patientSide || $providerPercent === null || $providerPercent < 1 || $providerPercent > 99) {
            return 'PARTIAL_PERCENT_UNKNOWN';
        }

        return intdiv($payment->amount * $providerPercent, 100) ?: 'ROUNDS_TO_ZERO';
    }
}
