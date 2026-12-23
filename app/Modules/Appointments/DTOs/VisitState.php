<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

final class VisitState
{
    public function __construct(
        public readonly AppointmentStatus $status,
        public readonly CarbonImmutable $startsAt,
        public readonly CarbonImmutable $endsAt,
    ) {}
}
