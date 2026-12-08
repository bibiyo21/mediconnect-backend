<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

final class InvalidWebhookSignature extends DomainException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Unauthenticated;
    }

    public function report(): bool
    {
        return true; // recorded as a security event
    }
}
