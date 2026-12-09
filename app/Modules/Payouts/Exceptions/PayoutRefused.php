<?php

namespace App\Modules\Payouts\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/**
 * A payout step that cannot be done. 409 INVALID_STATE_TRANSITION by default (reason_code says which rule), or 422 VALIDATION_FAILED with
 * the field named. Messages carry no account data.
 */
final class PayoutRefused extends DomainException
{
    /** @param array<string, list<string>> $fieldErrors */
    public function __construct(private readonly string $reason, string $message, private readonly ErrorCode $error = ErrorCode::InvalidStateTransition, private readonly array $fieldErrors = [])
    {
        parent::__construct($message);
    }

    public static function field(string $field, string $reason, string $message): self
    {
        return new self($reason, $message, ErrorCode::ValidationFailed, [$field => [$message]]);
    }

    public function errorCode(): ErrorCode
    {
        return $this->error;
    }

    public function errors(): array
    {
        return $this->fieldErrors;
    }

    /** A refused payout step is routine (409/422): true tells Laravel it is handled, so nothing is reported or logged. */
    public function report(): bool
    {
        return true;
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }
}
