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

    /** The payout is no longer in the status the caller saw. Nothing changed; `errors.current_status` carries the status it has now. */
    public static function statusChanged(string $current): self
    {
        return new self('payout_status_changed', 'The payout has changed since you opened it. Reload it and check its current status before you act.', ErrorCode::InvalidStateTransition, ['current_status' => [$current]]);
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
