<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Turns a recorded refund entitlement into one REQUESTED refund of the captured money. Staff decide it (RefundDecisions). */
final class CancellationRefundRequests implements CancellationRefunds
{
    public function __construct(private readonly RecordsAudit $audit) {}

    public function request(string $appointmentId, RefundEligibility $eligibility, bool $patientSide, ?string $requestedBy, bool $system = false): void
    {
        if ($eligibility === RefundEligibility::None) {
            return;
        }
        // The payment that holds the booking: captured, with nothing already set aside to return it (an extra payment has its own row).
        $payment = Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)
            ->where('status', PaymentStatus::Paid->value)
            ->whereNotExists(fn ($q) => $q->from('refunds')->whereColumn('refunds.payment_id', 'payments.id'))
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()->first();
        if ($payment === null) {
            return;
        }
        if ($eligibility === RefundEligibility::Partial) {
            // No document says how a partial amount is calculated, so none is invented: a person handles it.
            $this->audit->record('refunds.not_requested', 'payment', $payment->id, ['why' => 'PARTIAL_AMOUNT_UNDEFINED'], system: $system);
            Log::warning('A partial refund entitlement needs manual handling', ['metric' => 'PAYMENT_FAILURES', 'payment_id' => $payment->id]);

            return;
        }
        $reason = $patientSide ? 'PATIENT_CANCELLATION' : 'DOCTOR_CANCELLATION';
        $refund = new Refund;
        $refund->forceFill(['payment_id' => $payment->id, 'amount' => $payment->amount, 'currency' => $payment->currency,
            'reason_code' => $reason, 'status' => 'REQUESTED', 'requested_by' => $requestedBy])->save();
        $this->audit->record('refunds.requested', 'refund', $refund->id, ['payment_id' => $payment->id, 'reason' => $reason, 'amount' => $refund->amount], system: $system);
    }

    public function openMissing(): int
    {
        $count = fn (): int => DB::table('refunds')->whereIn('reason_code', Refund::CANCELLATION_REASONS)->count();
        $before = $count();
        $rows = DB::table('appointments')->where('status', AppointmentStatus::Cancelled->value)
            ->whereIn('refund_eligibility', [RefundEligibility::Full->value, RefundEligibility::Partial->value])
            ->orderBy('id')->get(['id', 'refund_eligibility', 'cancelled_by_party', 'cancellation_reason']);
        foreach ($rows as $row) {
            DB::transaction(function () use ($row) {
                $actor = DB::table('appointment_status_history')->where('appointment_id', $row->id)
                    ->where('to_status', AppointmentStatus::Cancelled->value)->value('actor_id');
                $this->request((string) $row->id, RefundEligibility::from((string) $row->refund_eligibility),
                    $row->cancelled_by_party === CancellationParty::Patient->value || $row->cancellation_reason === CancellationReason::PatientRequest->value,
                    is_string($actor) ? $actor : null, system: true);
            });
        }

        return $count() - $before;
    }
}
