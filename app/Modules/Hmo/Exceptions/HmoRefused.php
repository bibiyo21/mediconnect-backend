<?php

namespace App\Modules\Hmo\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** An HMO directory step that cannot be done. 409 INVALID_STATE_TRANSITION by default (reason_code names the rule), 404, or 422 with the field named. Messages carry no patient data. */
final class HmoRefused extends DomainException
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

    public static function notFound(string $what): self
    {
        return new self('not_found', "{$what} was not found.", ErrorCode::NotFound);
    }

    public static function busy(): self
    {
        return new self('busy', 'Another change to this organization is in progress. Try again.', ErrorCode::ConcurrentModification);
    }

    public function errorCode(): ErrorCode
    {
        return $this->error;
    }

    public function errors(): array
    {
        return $this->fieldErrors;
    }

    public function report(): bool
    {
        return true;
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }
}
