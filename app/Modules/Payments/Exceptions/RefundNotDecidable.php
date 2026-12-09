<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** 409: this refund cannot be decided. reason_code: already_decided, manual_only, payment_not_refundable or doctor_already_paid. */
final class RefundNotDecidable extends DomainException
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
