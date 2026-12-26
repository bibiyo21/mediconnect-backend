<?php

namespace App\Modules\Appointments\Http\Resources;

use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Models\AppointmentStatusHistory;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Doctors\Models\DoctorService;
use App\Modules\Patients\Models\PatientProfile;
use Illuminate\Http\Request;

/**
 * One appointment with its status history (no actor identities) and the actions open to the caller.
 *
 * @property array{appointment: Appointment, patient: PatientProfile|null, doctor: DoctorProfile|null, location: ClinicLocation|null, service: DoctorService|null, hold: AppointmentSlotReservation|null, sees_payment: bool, due_at_clinic: int|null, paid_at_clinic: int|null, discounted_at_clinic: int|null, paid_online: int|null, due_online: int|null, fee_waived_by_clinic: bool, approval_mode: string|null, expiry_reason: string|null, has_open_reschedule_proposal: bool, history: list<AppointmentStatusHistory>, reschedule_proposal: array{id: string, proposed_by: string, starts_at: string, ends_at: string, expires_at: string, free_cancel_until_if_accepted: string|null, kept_if_accepted?: array{amount: int, currency: string}}|null, allowed_actions: list<string>, pay_blocked_reason: string|null, coverage: array{id: string, status: string, loa_required: bool|null, checked_at: string|null, self_pay_consented: bool, blocking_reason: array{code: string, message: string}|null}|null, clinic_payment: array{amount_collected: int, currency: string, recorded_at: string}|null, desk_payments: list<array{id: string, amount_collected: int, currency: string, method: string|null, reference?: string|null, recorded_at: string}>|null, lawful_discount?: array{id: string, kind: string, amount: int, currency: string, recorded_at: string}, cancellation_preview?: array{refund_eligibility: string|null, refund_request_amount: array{amount: int, currency: string}|null, free_cancel_until: string|null, refund_by_itself?: true}|null} $resource
 */
final class AppointmentDetailResource extends AppointmentResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $history = $this->resource['history'];
        $actions = $this->resource['allowed_actions'];

        return [
            ...parent::toArray($request),
            /** @var list<array{from_status: string|null, to_status: string, actor_type: string, reason: string|null, occurred_at: string}> */
            'history' => array_map(fn (AppointmentStatusHistory $h) => [
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'actor_type' => $h->actor_type,
                // A code (a cancellation reason, RESCHEDULED, ...), never free text.
                'reason' => $h->getAttribute('reason'),
                'occurred_at' => $h->getAttribute('occurred_at')->utc()->toIso8601ZuluString(),
            ], $history),
            /** @var list<'pay'|'cancel'|'reschedule'|'accept_reschedule'|'decline_reschedule'|'propose_reschedule'|'withdraw_reschedule'|'check_in'|'no_show'|'complete'|'record_clinic_payment'|'record_lawful_discount'|'approve'|'decline'|'waive_fee'> */
            'allowed_actions' => $actions,
            /**
             * Why `pay` is not in `allowed_actions`, sent only while the appointment is PENDING_PAYMENT: the refusal `POST /payments`
             * would give this caller now. `not_the_payer`: only the patient or guardian pays. `online_payment_unavailable`: no online
             * payment can be taken at the moment.
             *
             * @var 'not_the_payer'|'online_payment_unavailable'|'not_awaiting_payment'|'hold_expired'|'approval_time_passed'|'payment_under_review'
             */
            'pay_blocked_reason' => $this->when($this->resource['pay_blocked_reason'] !== null, fn () => $this->resource['pay_blocked_reason']),
            /**
             * A new time the clinic or doctor proposed that still waits for the patient, else null. The appointment has not moved.
             * `free_cancel_until_if_accepted` is null for a free appointment, one paid at the clinic and one whose reservation fee is never returned; a past value means no free cancel at the new time (also when the
             * current free-cancel cutoff has already passed: accepting does not reopen it). Where nothing is ever kept it is the new start. Judged at the time of this read.
             *
             * `kept_if_accepted` is what a late cancel would keep, after accepting, of the money paid online, in minor units; 0 where nothing is
             * kept. Not sent where the accepted terms say nothing about it, for HMO, free and pay-at-clinic visits, or to a caller without
             * `payments.view` on this appointment.
             *
             * @var array{id: string, proposed_by: 'DOCTOR'|'CLINIC', starts_at: string, ends_at: string, expires_at: string, free_cancel_until_if_accepted: string|null, kept_if_accepted?: array{amount: int, currency: string}}|null
             */
            'reschedule_proposal' => $this->resource['reschedule_proposal'],
            /**
             * Single read (GET) only, absent on write answers. What cancelling now would give the patient or guardian; null for everyone
             * else and when `cancel` is not in `allowed_actions`. `refund_eligibility` is the policy entitlement (FULL, NONE, or PARTIAL where
             * the accepted terms keep the reservation fee and return the rest), null when there is nothing to refund (free or unpaid). Word a refund only from `refund_request_amount`: what the
             * cancel would ask staff to refund from captured money, null when it would ask for nothing (also possible with FULL); staff still
             * decide it, no money moves by itself. `free_cancel_until` is when the answer changes: free up to and including the free-cancel
             * cutoff (past once it has passed), or the start while the appointment is flagged `needs_rescheduling` or when nothing is ever
             * kept; null when there is nothing to refund or the reservation fee is never returned. Judged at the time of this read: send `expected_refund_eligibility` with the cancel.
             * `refund_by_itself` is sent only while the booking waits for the clinic and money was paid online: cancelling now returns
             * it all without anyone deciding, and no staff decision is needed. Send `expected_refund_by_itself` with the cancel, true
             * when it was shown, so an approval in the meantime cancels nothing.
             *
             * @var array{refund_eligibility: 'FULL'|'PARTIAL'|'NONE'|null, refund_request_amount: array{amount: int, currency: string}|null, free_cancel_until: string|null, refund_by_itself?: bool}|null
             */
            'cancellation_preview' => $this->when(array_key_exists('cancellation_preview', $this->resource), fn () => $this->resource['cancellation_preview'] ?? null),
            /**
             * HMO only. A visit is confirmed whatever coverage says. When the status is REJECTED or UNAVAILABLE the patient may consent to
             * pay (POST /hmos/coverage-checks/{id}/self-pay-consent) or cancel.
             *
             * `blocking_reason` is set when coverage cannot be confirmed as the visit stands (for example after a move): warn the reader.
             *
             * @var array{id: string, status: 'NOT_CHECKED'|'PENDING'|'VERIFIED'|'REJECTED'|'EXPIRED'|'UNAVAILABLE', loa_required: bool|null, checked_at: string|null, self_pay_consented: bool, blocking_reason: array{code: string, message: string}|null}|null
             */
            'coverage' => $this->resource['coverage'],
            /**
             * HMO only: what the clinic recorded that the patient paid at the desk (`amount_collected` in minor units), or null. Not an
             * official receipt. A voided record is not shown.
             *
             * @var array{amount_collected: int, currency: string, recorded_at: string}|null
             */
            'clinic_payment' => $this->resource['clinic_payment'],
            /**
             * The part-payments the clinic recorded for a self-pay visit, oldest first; voided ones are left out. Absent when there is
             * none. `reference` goes to members of the clinic only.
             *
             * @var list<array{id: string, amount_collected: int, currency: string, method: 'CASH'|'CARD'|'BANK_TRANSFER'|'OTHER'|null, reference?: string|null, recorded_at: string}>
             */
            'desk_payments' => $this->when($this->resource['desk_payments'] !== null, fn () => $this->resource['desk_payments']),
            /**
             * The lawful discount of the completed visit, absent when there is none and for the doctor. Its amount is
             * `discounted_at_clinic`, which everyone on the visit sees.
             *
             * @var array{id: string, kind: 'SENIOR_CITIZEN'|'PWD', amount: int, currency: string, recorded_at: string}
             */
            'lawful_discount' => $this->when(isset($this->resource['lawful_discount']), fn () => $this->resource['lawful_discount'] ?? null),
            /** The service mode this booking is for; a move must offer a time of the same mode. */
            'doctor_service_mode_id' => (string) $this->resource['appointment']->getAttribute('doctor_service_mode_id'),
        ];
    }
}
