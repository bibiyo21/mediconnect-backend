<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Notifications\Contracts\SendsNotifications;

/**
 * In-app notices (§18.3). Generic text and identifiers only. In-app only for now: a push type needs a user-switchable preference group,
 * and adding one changes the preferences contract the mobile app writes in full.
 */
final class AppointmentNotices
{
    public function __construct(
        private readonly SendsNotifications $notifications,
        private readonly AppointmentAccess $access,
        private readonly ClinicAccess $clinics,
    ) {}

    public function booked(Appointment $appointment, bool $clinicApproves = false): void
    {
        [$title, $body, $doctorBody] = match ($appointment->status) {
            'CONFIRMED' => ['Appointment booked', 'Your appointment is confirmed.', 'A new appointment was added to your calendar.'],
            'PENDING_CONFIRMATION' => ['Appointment requested', 'Your request was sent to the clinic. It is not confirmed until the clinic approves it.',
                'A new appointment request is waiting for approval.'],
            default => ['Appointment booked', $clinicApproves ? 'Your appointment request was saved. Pay to send it to the clinic, which then has to approve it.'
                : 'Your appointment request was saved. Payment is needed to confirm it.', 'A new appointment was added to your calendar.'],
        };
        $this->send($appointment, 'appointments.booking_created', $title, $body, $doctorBody);
        if ($appointment->status === 'PENDING_CONFIRMATION') {
            $this->approvers($appointment, 'appointments.booking_created', $title, $doctorBody);
        }
    }

    /** The payment of a booking the clinic approves by hand arrived: now the clinic is asked. */
    public function paidAwaitingApproval(Appointment $appointment): void
    {
        $this->send($appointment, 'appointments.approval_requested', 'Appointment requested',
            'Your payment was received and your request was sent to the clinic. It is not confirmed until the clinic approves it.',
            'A new appointment request is waiting for approval.');
        $this->approvers($appointment, 'appointments.approval_requested', 'Appointment requested', 'A new appointment request is waiting for approval.');
    }

    /**
     * The clinic members who can answer a waiting request (review book6 A-2); without this nobody there learns of it before it expires.
     * Whoever was already told as the patient, a guardian or the doctor is not told twice.
     */
    private function approvers(Appointment $appointment, string $type, string $title, string $body): void
    {
        $location = $appointment->clinic_location_id;
        if ($location === null) {
            return;
        }
        $told = [...$this->access->patientUserIds($appointment->patient_profile_id), DoctorProfile::query()->whereKey($appointment->doctor_profile_id)->value('user_id')];
        foreach (array_diff($this->clinics->memberUserIdsAllowedAtLocation('appointments.approve', $location), $told) as $userId) {
            $this->notifications->notify($userId, $type, $title, $body, ['appointment_id' => $appointment->id], false);
        }
    }

    public function approved(Appointment $appointment): void
    {
        // Approved while the doctor cannot keep the time (leave, a changed schedule): "confirmed" alone would mislead (review book6 A-3).
        $this->confirmed($appointment, $appointment->getAttribute('needs_rescheduling')
            ? 'The clinic approved your appointment, but the time may have to change. Open the app for details.'
            : 'The clinic approved your appointment. It is confirmed.');
    }

    public function declined(Appointment $appointment): void
    {
        $this->send($appointment, 'appointments.declined', 'Appointment not approved', 'The clinic did not approve your appointment request. Open the app for details.',
            'An appointment request was declined.');
    }

    public function approvalExpired(Appointment $appointment): void
    {
        $this->send($appointment, 'appointments.expired', 'Appointment request expired', 'The clinic did not answer your request in time, so it was not confirmed and the time was released.',
            'An appointment request expired without an answer.');
    }

    public function confirmed(Appointment $appointment, string $patientBody = 'Your payment was received and your appointment is confirmed.'): void
    {
        $this->send($appointment, 'appointments.confirmed', 'Appointment confirmed', $patientBody, 'An appointment in your calendar was confirmed.');
    }

    public function rescheduled(Appointment $appointment): void
    {
        $this->send($appointment, 'appointments.rescheduled', 'Appointment moved', 'Your appointment was moved to a new time. Open the app for details.', 'An appointment in your calendar was moved.');
    }

    public function rescheduleProposed(Appointment $appointment): void
    {
        $this->patients($appointment, 'appointments.reschedule_proposed', 'New time proposed',
            'A new time was proposed for your appointment. Open the app to accept or decline. Nothing changes unless you accept.');
    }

    public function rescheduleWithdrawn(Appointment $appointment): void
    {
        $this->patients($appointment, 'appointments.reschedule_withdrawn', 'Proposed time withdrawn', 'A proposed new time was withdrawn. Your appointment has not changed.');
    }

    /** To the person who proposed the time; null when they no longer have access to the appointment. */
    public function rescheduleDeclined(Appointment $appointment, ?string $proposerId): void
    {
        if ($proposerId !== null) {
            $this->notifications->notify($proposerId, 'appointments.reschedule_declined', 'Proposed time declined',
                'A proposed new time was declined. The appointment has not changed.', ['appointment_id' => $appointment->id], false);
        }
    }

    public function rescheduleExpired(Appointment $appointment, ?string $proposerId): void
    {
        if ($proposerId !== null) {
            $this->notifications->notify($proposerId, 'appointments.reschedule_expired', 'Proposed time expired',
                'A proposed new time was not answered. The appointment has not changed.', ['appointment_id' => $appointment->id], false);
        }
        $this->patients($appointment, 'appointments.reschedule_expired', 'Proposed time expired', 'A proposed new time has expired. Your appointment has not changed.');
    }

    public function originalTimeStands(Appointment $appointment): void
    {
        $this->patients($appointment, 'appointments.original_time_stands', 'Appointment time unchanged',
            'Your appointment keeps its original time. It no longer needs a new one.');
    }

    /** Coverage could not be confirmed. Nothing about the HMO or money on a lock screen (§18.3). */
    public function needsAttention(Appointment $appointment): void
    {
        $this->patients($appointment, 'appointments.needs_attention', 'Appointment needs your attention', 'Open the app to see an update on your appointment.');
    }

    public function walkInNeedsAttention(string $patientProfileId, string $entryId): void
    {
        foreach ($this->access->patientUserIds($patientProfileId) as $userId) {
            $this->notifications->notify($userId, 'appointments.needs_attention', 'Your visit needs your attention', 'Open the app to see an update on your visit.', ['walkin_entry_id' => $entryId], false);
        }
    }

    private function patients(Appointment $appointment, string $type, string $title, string $body): void
    {
        foreach ($this->access->patientUserIds($appointment->patient_profile_id) as $userId) {
            $this->notifications->notify($userId, $type, $title, $body, ['appointment_id' => $appointment->id], false);
        }
    }

    public function cancelled(Appointment $appointment): void
    {
        // The patient must be able to dispute a cancel that someone recorded as theirs.
        $body = $appointment->getAttribute('cancellation_reason') === CancellationReason::PatientRequest->value
            ? 'An appointment was cancelled and recorded as your request. Contact the clinic if you did not ask for this.'
            : 'An appointment was cancelled. Open the app for details.';
        $this->send($appointment, 'appointments.cancelled', 'Appointment cancelled', $body, 'An appointment in your calendar was cancelled.');
    }

    /** To the patient only; nothing clinical, and no money. */
    public function completed(Appointment $appointment): void
    {
        $this->patients($appointment, 'appointments.completed', 'Visit completed', 'Your visit was marked completed.');
    }

    public function expired(Appointment $appointment): void
    {
        foreach ($this->access->patientUserIds($appointment->patient_profile_id) as $userId) {
            $this->notifications->notify($userId, 'appointments.expired', 'Booking expired', 'A booking was not completed in time and the time was released.', ['appointment_id' => $appointment->id], false);
        }
    }

    private function send(Appointment $appointment, string $type, string $title, string $patientBody, string $doctorBody): void
    {
        $data = ['appointment_id' => $appointment->id];
        $patients = $this->access->patientUserIds($appointment->patient_profile_id);
        foreach ($patients as $userId) {
            $this->notifications->notify($userId, $type, $title, $patientBody, $data, false);
        }
        $doctor = DoctorProfile::query()->whereKey($appointment->doctor_profile_id)->value('user_id');
        if (is_string($doctor) && ! in_array($doctor, $patients, true)) {
            $this->notifications->notify($doctor, $type, $title, $doctorBody, $data, false);
        }
    }
}
