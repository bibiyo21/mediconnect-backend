<?php

namespace App\Modules\Consultations\DTOs;

use Carbon\CarbonImmutable;

/** What Appointments tells Consultations about a booked visit. Ids and times only, no personal data. */
final class AppointmentVisit
{
    public function __construct(
        public readonly string $appointmentId,
        public readonly string $doctorProfileId,
        public readonly string $patientProfileId,
        public readonly string $consultationType,
        public readonly CarbonImmutable $startsAt,
        public readonly CarbonImmutable $endsAt,
    ) {}
}
