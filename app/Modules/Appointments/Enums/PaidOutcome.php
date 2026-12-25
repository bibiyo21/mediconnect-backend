<?php

namespace App\Modules\Appointments\Enums;

/** What a captured payment did to its appointment (D-10). */
enum PaidOutcome: string
{
    case Confirmed = 'CONFIRMED';
    /** The money is captured and the booking now waits for the clinic's approval (booking fees increment 9). */
    case AwaitingApproval = 'AWAITING_APPROVAL';
    /** The booking can no longer be honoured: the start passed or the time was taken. The money goes back in full (D-10). */
    case SlotLost = 'SLOT_LOST';
    /** The patient or the clinic had cancelled it before the money was processed. It goes back in full (D-10a). */
    case BookingCancelled = 'BOOKING_CANCELLED';
    /** The appointment was already confirmed: this money is extra. */
    case AlreadyConfirmed = 'ALREADY_CONFIRMED';
}
