<?php

namespace App\Modules\Appointments\Enums;

/** How much of a self-pay booking is paid online now (docs/decisions/booking-fees-design.md section 8). */
enum PaymentChoice: string
{
    case Clinic = 'CLINIC';
    case ReservationFee = 'RESERVATION_FEE';
    case FullOnline = 'FULL_ONLINE';
}
