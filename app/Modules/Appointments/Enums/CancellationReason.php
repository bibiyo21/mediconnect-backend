<?php

namespace App\Modules\Appointments\Enums;

/**
 * Why an appointment was cancelled. A code only: free text could carry clinical detail. The patient and the provider each have their own
 * list. Only clinic staff may use
 * PATIENT_REQUEST (a patient who phoned; refunds then follow the patient's rule), so a doctor cannot turn their own cancel into one.
 */
enum CancellationReason: string
{
    case ScheduleConflict = 'SCHEDULE_CONFLICT';
    case NoLongerNeeded = 'NO_LONGER_NEEDED';
    case BookedByMistake = 'BOOKED_BY_MISTAKE';
    case DoctorUnavailable = 'DOCTOR_UNAVAILABLE';
    case ClinicClosed = 'CLINIC_CLOSED';
    case PatientRequest = 'PATIENT_REQUEST';
    case Other = 'OTHER';

    /** @return list<self> */
    public static function forParty(CancellationParty $party): array
    {
        return match ($party) {
            CancellationParty::Patient => [self::ScheduleConflict, self::NoLongerNeeded, self::BookedByMistake, self::Other],
            CancellationParty::Clinic => [self::DoctorUnavailable, self::ClinicClosed, self::PatientRequest, self::Other],
            CancellationParty::Doctor, CancellationParty::System => [self::DoctorUnavailable, self::ClinicClosed, self::Other],
        };
    }
}
