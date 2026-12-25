<?php

namespace App\Modules\Appointments\Enums;

/** Why a clinic manager waived a reservation fee (booking fees increment 12). Codes only: none says anything about the patient's health. */
enum FeeWaiverReason: string
{
    case FollowUpVisit = 'FOLLOW_UP_VISIT';
    case OnlinePaymentNotPossible = 'ONLINE_PAYMENT_NOT_POSSIBLE';
    case ClinicError = 'CLINIC_ERROR';
    case Goodwill = 'GOODWILL';
    case Other = 'OTHER';
}
