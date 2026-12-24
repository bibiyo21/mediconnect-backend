<?php

namespace App\Modules\Clinics\Enums;

/** An invitation to join a clinic's team (HAG-125). The clinic sees PENDING and DECLINED alike, as "waiting". */
enum InvitationStatus: string
{
    case Pending = 'PENDING';
    case Accepted = 'ACCEPTED';
    case Declined = 'DECLINED';
    case Withdrawn = 'WITHDRAWN';
    case Expired = 'EXPIRED';
}
