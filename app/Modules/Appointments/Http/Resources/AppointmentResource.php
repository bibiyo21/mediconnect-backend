<?php

namespace App\Modules\Appointments\Http\Resources;

use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Doctors\Models\DoctorService;
use App\Modules\Patients\Models\PatientProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One appointment. `refund_eligibility` records what the booking policy allows; it is not a refund and no money has been taken yet.
 * It and `hold_expires_at` are null for a caller without `payments.view` on this appointment (clinic staff).
 *
 * @property array{appointment: Appointment, patient: PatientProfile|null, doctor: DoctorProfile|null, location: ClinicLocation|null, service: DoctorService|null, hold: AppointmentSlotReservation|null, sees_payment: bool, due_at_clinic: int|null, paid_at_clinic: int|null, discounted_at_clinic: int|null, paid_online: int|null, due_online: int|null, fee_waived_by_clinic: bool, approval_mode: string|null, expiry_reason: 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'|null, has_open_reschedule_proposal: bool} $resource
 */
class AppointmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        ['appointment' => $a, 'patient' => $patient, 'doctor' => $doctor, 'location' => $location, 'service' => $service, 'hold' => $hold, 'sees_payment' => $seesPayment, 'has_open_reschedule_proposal' => $proposed] = $this->resource;

        $waitingUntil = AppointmentActions::waitingUntil($a);
        $dueAtClinic = $this->resource['due_at_clinic'];
        $paidOnline = $this->resource['paid_online'];
        $dueOnline = $this->resource['due_online'];

        return [
            'id' => $a->id,
            'reference_code' => $a->reference_code,
            /** @var 'PENDING_PAYMENT'|'PENDING_CONFIRMATION'|'CONFIRMED'|'CHECKED_IN'|'IN_PROGRESS'|'COMPLETED'|'CANCELLED'|'EXPIRED'|'NO_SHOW'|'INTERRUPTED' */
            'status' => $a->status,
            /** @var 'IN_PERSON'|'ONLINE' */
            'consultation_type' => $a->consultation_type,
            'starts_at' => $a->starts_at->utc()->toIso8601ZuluString(),
            'ends_at' => $a->ends_at->utc()->toIso8601ZuluString(),
            'timezone' => (string) $a->timezone,
            'patient' => ['id' => $a->patient_profile_id, 'first_name' => (string) $patient?->first_name, 'last_name' => (string) $patient?->last_name],
            'doctor' => ['id' => $a->doctor_profile_id, 'display_name' => (string) $doctor?->display_name],
            'location' => $location === null ? null : ['id' => (string) $location->id, 'name' => (string) $location->name, 'clinic_id' => (string) $location->clinic_id, 'clinic_name' => (string) $location->clinic?->name],
            'service' => ['id' => (string) $a->getAttribute('doctor_service_id'), 'name' => (string) $service?->name],
            /** @var 'SELF_PAY'|'HMO' */
            'payer_type' => $a->payer_type,
            /** Minor units, fixed by the server at booking. */
            'fee' => [
                /** @var int */
                'amount' => $a->fee_amount,
                'currency' => $a->currency,
            ],
            /**
             * Sent only for a booking with accepted terms: what is to be collected at the clinic, in minor units; 0 where all of it is paid
             * online. For one paid at the clinic nothing was paid online and no payment is expected: do not show it as paid or as waiting
             * for a payment. 0 once the visit will not take place (CANCELLED, EXPIRED, NO_SHOW). It is what is still to be collected: what the
             * clinic has recorded after completion is taken off, and a voided record is added back.
             *
             * @var array{amount: int, currency: string}
             */
            'due_at_clinic' => $this->when($dueAtClinic !== null, fn () => ['amount' => (int) $dueAtClinic, 'currency' => $a->currency]),
            /**
             * Sent only once the clinic has recorded a payment of a self-pay visit with accepted terms: all it has recorded, in minor
             * units, as the clinic states it.
             *
             * @var array{amount: int, currency: string}
             */
            'paid_at_clinic' => $this->when($this->resource['paid_at_clinic'] !== null, fn () => ['amount' => (int) $this->resource['paid_at_clinic'], 'currency' => $a->currency]),
            /**
             * Sent only where a lawful discount (senior citizen, person with disability) was recorded for the completed visit: the amount
             * taken off what is due at the clinic, in minor units. It is not money paid.
             *
             * @var array{amount: int, currency: string}
             */
            'discounted_at_clinic' => $this->when($this->resource['discounted_at_clinic'] !== null, fn () => ['amount' => (int) $this->resource['discounted_at_clinic'], 'currency' => $a->currency]),
            /**
             * Sent only for a booking with accepted terms that pays online, its reservation fee or everything: the money received for the visit and not returned, in minor
             * units. Money still to be returned after a cancellation is counted until it has gone back. Null for a caller without
             * `payments.view` on this appointment.
             *
             * @var array{amount: int, currency: string}|null
             */
            'paid_online' => $this->when($paidOnline !== null, fn () => $seesPayment ? ['amount' => (int) $paidOnline, 'currency' => $a->currency] : null),
            /**
             * Sent with `paid_online`: what is still to be paid online. Not 0 only while the booking is PENDING_PAYMENT. Null for a caller
             * without `payments.view` on this appointment.
             *
             * @var array{amount: int, currency: string}|null
             */
            'due_online' => $this->when($dueOnline !== null, fn () => $seesPayment ? ['amount' => (int) $dueOnline, 'currency' => $a->currency] : null),
            /**
             * The clinic's staff waived the reservation fee of this booking: nothing was to be paid online. Neither why nor who is told.
             * False for a reduction the clinic's follow-up rule gave.
             *
             * @var bool
             */
            'reservation_fee_waived_by_clinic' => $this->resource['fee_waived_by_clinic'],
            /**
             * Sent only for a booking with accepted terms: how the clinic confirms it, as those terms say. MANUAL: the clinic must approve
             * it, after any online payment. It stays once the booking is answered.
             *
             * @var 'AUTO'|'MANUAL'
             */
            'approval_mode' => $this->when($this->resource['approval_mode'] !== null, fn () => $this->resource['approval_mode']),
            /** For PENDING_PAYMENT: when the time is released if payment is not completed. */
            'hold_expires_at' => $hold === null || ! $seesPayment ? null : $hold->getAttribute('expires_at')->utc()->toIso8601ZuluString(),
            /**
             * Sent only while the booking waits for the clinic (PENDING_CONFIRMATION): the last moment it can be approved or declined;
             * unanswered, the booking then expires.
             */
            'confirm_by' => $this->when($waitingUntil !== null, fn () => (string) $waitingUntil?->utc()->toIso8601ZuluString()),
            /**
             * Sent only for an EXPIRED booking of a clinic that approves by hand: the clinic did not answer in time, or the payment came
             * too late for it to answer. Anything paid online is returned in full.
             *
             * @var 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'
             */
            'expiry_reason' => $this->when($this->resource['expiry_reason'] !== null, fn () => $this->resource['expiry_reason']),
            /** @var 'PATIENT'|'DOCTOR'|'CLINIC'|'SYSTEM'|null */
            'cancelled_by_party' => $a->getAttribute('cancelled_by_party'),
            /** A reason code. */
            'cancellation_reason' => $a->getAttribute('cancellation_reason') === null ? null : (string) $a->getAttribute('cancellation_reason'),
            /** @var 'FULL'|'PARTIAL'|'NONE'|null */
            'refund_eligibility' => $seesPayment ? $a->getAttribute('refund_eligibility') : null,
            'needs_rescheduling' => (bool) $a->getAttribute('needs_rescheduling'),
            'checked_in_at' => $a->getAttribute('checked_in_at')?->utc()->toIso8601ZuluString(),
            /** A new time the clinic or doctor proposed is open and not expired. The appointment has not moved; details are in `reschedule_proposal` of the single read. */
            'has_open_reschedule_proposal' => (bool) $proposed,
        ];
    }
}
