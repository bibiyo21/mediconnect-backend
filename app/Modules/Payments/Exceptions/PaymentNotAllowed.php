<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** 409: this booking cannot be paid now. reason_code: not_awaiting_payment, hold_expired or payment_in_progress. */
final class PaymentNotAllowed extends DomainException
{
    public function __construct(private readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::InvalidStateTransition;
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }

    public function report(): bool
    {
        return true;
    }
}
