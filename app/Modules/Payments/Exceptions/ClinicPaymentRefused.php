<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/**
 * A clinic payment or lawful discount cannot be recorded or voided. reason_code: not_self_pay_at_clinic, consent_missing, visit_not_completed, nothing_to_pay,
 * already_recorded, balance_changed, no_desk_balance, already_voided (409) or conflict_of_interest (403).
 */
final class ClinicPaymentRefused extends DomainException
{
    public function __construct(private readonly string $reason, string $message, private readonly ErrorCode $errorCode = ErrorCode::InvalidStateTransition)
    {
        parent::__construct($message);
    }

    public function errorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }
}
