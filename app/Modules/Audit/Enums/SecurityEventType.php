<?php

namespace App\Modules\Audit\Enums;

enum SecurityEventType: string
{
    case LoginFailed = 'LOGIN_FAILED';
    case LoginSucceeded = 'LOGIN_SUCCEEDED';
    case RefreshTokenReuse = 'REFRESH_TOKEN_REUSE';
    case MfaFailed = 'MFA_FAILED';
    case MfaEnrolled = 'MFA_ENROLLED';
    case RecoveryCodeUsed = 'RECOVERY_CODE_USED';
    case RecoveryCodesRegenerated = 'RECOVERY_CODES_REGENERATED';
    case MfaReset = 'MFA_RESET';
    case OtpLocked = 'OTP_LOCKED';
    case PasswordReset = 'PASSWORD_RESET';
    case PasswordChanged = 'PASSWORD_CHANGED';
    case PasswordCheckFailed = 'PASSWORD_CHECK_FAILED';
    case DeviceRevoked = 'DEVICE_REVOKED';
    case SuspendedAccountLogin = 'SUSPENDED_ACCOUNT_LOGIN';
    case ContactChanged = 'CONTACT_CHANGED';
    case AccountDeletionRequested = 'ACCOUNT_DELETION_REQUESTED';
    case AccountDeletionCancelled = 'ACCOUNT_DELETION_CANCELLED';
    case AccountAnonymized = 'ACCOUNT_ANONYMIZED';
    case MalwareDetected = 'MALWARE_DETECTED';
    case PaymentWebhookRejected = 'PAYMENT_WEBHOOK_REJECTED';
    case RealtimeSubscriptionDenied = 'REALTIME_SUBSCRIPTION_DENIED';
    case RealtimeTerminationFailed = 'REALTIME_TERMINATION_FAILED';
    case RealtimeReconcileRevoked = 'REALTIME_RECONCILE_REVOKED';
    case RealtimeReconcileFailed = 'REALTIME_RECONCILE_FAILED';
    case RealtimeChannelAnomaly = 'REALTIME_CHANNEL_ANOMALY';
    case RealtimeManualTerminate = 'REALTIME_MANUAL_TERMINATE';

    public function defaultSeverity(): Severity
    {
        return match ($this) {
            self::RefreshTokenReuse, self::MalwareDetected, self::RealtimeTerminationFailed, self::RealtimeReconcileFailed, self::RealtimeChannelAnomaly => Severity::High,
            self::PaymentWebhookRejected, self::LoginFailed, self::PasswordCheckFailed, self::MfaFailed, self::OtpLocked, self::SuspendedAccountLogin, self::RecoveryCodeUsed, self::MfaReset, self::RealtimeSubscriptionDenied, self::RealtimeReconcileRevoked, self::RealtimeManualTerminate => Severity::Warning,
            default => Severity::Info,
        };
    }
}
