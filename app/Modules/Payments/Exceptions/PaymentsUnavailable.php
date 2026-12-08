<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** 503: no gateway is configured, or it did not answer. Nothing was charged by us; the same Idempotency-Key may be retried. */
final class PaymentsUnavailable extends DomainException
{
    public function __construct(string $message = 'Online payment is not available right now. Please try again.')
    {
        parent::__construct($message);
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::DependencyUnavailable;
    }
}
