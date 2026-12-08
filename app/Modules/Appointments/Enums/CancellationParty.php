<?php

namespace App\Modules\Appointments\Enums;

/** appointments.cancelled_by_party. */
enum CancellationParty: string
{
    case Patient = 'PATIENT';
    case Doctor = 'DOCTOR';
    case Clinic = 'CLINIC';
    case System = 'SYSTEM';
}
