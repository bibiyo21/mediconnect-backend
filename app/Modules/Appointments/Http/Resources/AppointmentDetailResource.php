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
 * @property array{appointment: Appointment, patient: PatientProfile|null, doctor: DoctorProfile|null, location: ClinicLocation|null, service: DoctorService|null, hold: AppointmentSlotReservation|null, sees_payment: bool, has_open_reschedule_proposal: bool, history: list<AppointmentStatusHistory>, reschedule_proposal: array{id: string, proposed_by: string, starts_at: string, ends_at: string, expires_at: string, free_cancel_until_if_accepted: string|null}|null, allowed_actions: list<string>} $resource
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
            /** @var list<'pay'|'cancel'|'reschedule'|'accept_reschedule'|'decline_reschedule'|'propose_reschedule'|'withdraw_reschedule'|'check_in'|'no_show'> */
            'allowed_actions' => $actions,
            /**
             * A new time the clinic or doctor proposed that still waits for the patient, else null. The appointment has not moved.
             * `free_cancel_until_if_accepted` is null for a free appointment; a past value means no free cancel at the new time (also when the
             * current free-cancel cutoff has already passed: accepting does not reopen it). Judged at the time of this read.
             *
             * @var array{id: string, proposed_by: 'DOCTOR'|'CLINIC', starts_at: string, ends_at: string, expires_at: string, free_cancel_until_if_accepted: string|null}|null
             */
            'reschedule_proposal' => $this->resource['reschedule_proposal'],
            /** The service mode this booking is for; a move must offer a time of the same mode. */
            'doctor_service_mode_id' => (string) $this->resource['appointment']->getAttribute('doctor_service_mode_id'),
        ];
    }
}
