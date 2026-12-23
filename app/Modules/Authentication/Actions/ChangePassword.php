<?php

namespace App\Modules\Authentication\Actions;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Authentication\Enums\OtpPurpose;
use App\Modules\Authentication\Services\CurrentPassword;
use App\Modules\Authentication\Services\DeviceRevocation;
use App\Modules\Authentication\Services\OtpService;
use App\Modules\Notifications\Contracts\SendsOneTimeMessages;
use App\Modules\Users\Contracts\Accounts;
use App\Modules\Users\Models\User;
use App\Shared\Enums\DeliveryChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** A signed-in change of password: every other sign-in of the account ends, the one making the change stays. */
final class ChangePassword
{
    public function __construct(
        private readonly Accounts $accounts,
        private readonly DeviceRevocation $revocation,
        private readonly RecordsSecurityEvents $securityEvents,
        private readonly SendsOneTimeMessages $messages,
        private readonly CurrentPassword $currentPassword,
        private readonly OtpService $otp,
    ) {}

    public function handle(User $user, string $current, string $password, ?string $keepDeviceId): void
    {
        $this->currentPassword->confirm($user, $current);

        try {
            DB::transaction(function () use ($user, $current, $password, $keepDeviceId) {
                // Codes before the account row, the order a reset takes them in.
                $this->otp->voidOpen($user->id, OtpPurpose::ResetPassword);
                // Locked: of two changes at once, the second is checked against the password the first one set.
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                if (! Hash::check($current, $locked->password)) {
                    throw ValidationException::withMessages(['current_password' => ['The password is incorrect.']]);
                }
                $this->accounts->changePassword($user, $password);
                $this->revocation->revokeOtherDevices($user, $keepDeviceId);
            });
        } catch (ValidationException $e) {
            // Outside the transaction, so the wrong guess of the slower of two changes is recorded too.
            $this->securityEvents->record(SecurityEventType::PasswordCheckFailed, $user->id);
            throw $e;
        }

        $this->securityEvents->record(SecurityEventType::PasswordChanged, $user->id);
        $notice = 'Your MediConnect password was changed and your other devices were signed out. If you did not do this, reset your password now and contact support.';
        if ($user->email !== null) {
            $this->messages->sendNotice(DeliveryChannel::Email, $user->email, $notice);
        }
        if ($user->mobile_e164 !== null) {
            $this->messages->sendNotice(DeliveryChannel::Sms, $user->mobile_e164, $notice);
        }
    }
}
