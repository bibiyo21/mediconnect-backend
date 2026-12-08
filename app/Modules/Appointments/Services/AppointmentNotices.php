<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Notifications\Contracts\SendsNotifications;

/**
 * In-app notices (§18.3). Generic text and identifiers only. In-app only for now: a push type needs a user-switchable preference group,
 * and adding one changes the preferences contract the mobile app writes in full.
 */
final class AppointmentNotices
{
    public function __construct(private readonly SendsNotifications $notifications, private readonly AppointmentAccess $access) {}

    public function booked(Appointment $appointment): void
    {
        $body = $appointment->status === 'CONFIRMED' ? 'Your appointment is confirmed.' : 'Your appointment request was saved. Payment is needed to confirm it.';
        $this->send($appointment, 'appointments.booking_created', 'Appointment booked', $body, 'A new appointment was added to your calendar.');
    }

    public function confirmed(Appointment $appointment): void
    {
        $this->send($appointment, 'appointments.confirmed', 'Appointment confirmed', 'Your payment was received and your appointment is confirmed.', 'An appointment in your calendar was confirmed.');
    }

    public function rescheduled(Appointment $appointment): void
    {
        $this->send($appointment, 'appointments.rescheduled', 'Appointment moved', 'Your appointment was moved to a new time. Open the app for details.', 'An appointment in your calendar was moved.');
    }

    public function cancelled(Appointment $appointment): void
    {
        // The patient must be able to dispute a cancel that someone recorded as theirs.
        $body = $appointment->getAttribute('cancellation_reason') === CancellationReason::PatientRequest->value
            ? 'An appointment was cancelled and recorded as your request. Contact the clinic if you did not ask for this.'
            : 'An appointment was cancelled. Open the app for details.';
        $this->send($appointment, 'appointments.cancelled', 'Appointment cancelled', $body, 'An appointment in your calendar was cancelled.');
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
