<?php

namespace App\Modules\Rbac\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/**
 * A role-grant step that cannot be done: 403 FORBIDDEN (self-approval and the like), 404, 409 INVALID_STATE_TRANSITION by default, or 422 with
 * the field named. `reason_code` says which rule. Messages carry no personal data.
 */
final class RoleGrantRefused extends DomainException
{
    /** @param array<string, list<string>> $fieldErrors */
    public function __construct(private readonly string $reason, string $message, private readonly ErrorCode $error = ErrorCode::InvalidStateTransition, private readonly array $fieldErrors = [])
    {
        parent::__construct($message);
    }

    public static function forbidden(string $reason, string $message): self
    {
        return new self($reason, $message, ErrorCode::Forbidden);
    }

    public static function field(string $field, string $reason, string $message): self
    {
        return new self($reason, $message, ErrorCode::ValidationFailed, [$field => [$message]]);
    }

    public static function notFound(string $what = 'request'): self
    {
        return $what === 'user'
            ? new self('user_not_found', 'The account was not found.', ErrorCode::NotFound)
            : new self('request_not_found', 'The role grant request was not found.', ErrorCode::NotFound);
    }

    /** The request is no longer pending. `errors.current_status` carries the status it has now. */
    public static function decided(string $status): self
    {
        return new self('request_already_decided', 'This request was already decided or has expired. Reload it to see its outcome.', ErrorCode::InvalidStateTransition, ['current_status' => [$status]]);
    }

    public static function expired(): self
    {
        return new self('request_expired', 'This request expired before it was decided. A new request is needed.', ErrorCode::InvalidStateTransition, ['current_status' => ['EXPIRED']]);
    }

    public function errorCode(): ErrorCode
    {
        return $this->error;
    }

    public function errors(): array
    {
        return $this->fieldErrors;
    }

    /** A refused step is routine (403/404/409/422): true tells Laravel it is handled, so nothing is reported or logged. */
    public function report(): bool
    {
        return true;
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }
}
