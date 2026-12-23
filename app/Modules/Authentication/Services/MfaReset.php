<?php

namespace App\Modules\Authentication\Services;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Authentication\Contracts\ResetsMfa;
use App\Modules\Authentication\Models\MfaFactor;
use App\Modules\Notifications\Contracts\SendsOneTimeMessages;
use App\Modules\Users\Models\User;
use App\Shared\Enums\DeliveryChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MfaReset implements ResetsMfa
{
    private const NOTICE = 'Two-step verification on your MediConnect account was reset and you were signed out. Set it up again at your next sign-in. If you did not expect this, contact your administrator.';

    public function __construct(
        private readonly MfaService $mfa,
        private readonly DeviceRevocation $revocation,
        private readonly RecordsSecurityEvents $securityEvents,
        private readonly SendsOneTimeMessages $messages,
    ) {}

    public function isEnrolled(User $user): bool
    {
        return $this->mfa->isEnrolled($user);
    }

    public function reset(User $user): void
    {
        $factor = MfaFactor::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
        // The old secret is overwritten, not kept.
        $factor->forceFill(['secret_encrypted' => Str::random(32), 'confirmed_at' => null, 'recovery_codes_hashed' => null, 'last_used_timestep' => null, 'reset_at' => now()])->save();
        $this->revocation->revokeEverything($user);
        $this->securityEvents->record(SecurityEventType::MfaReset, $user->id);
        DB::afterCommit(function () use ($user) {
            if ($user->email !== null) {
                $this->messages->sendNotice(DeliveryChannel::Email, $user->email, self::NOTICE);
            }
            if ($user->mobile_e164 !== null) {
                $this->messages->sendNotice(DeliveryChannel::Sms, $user->mobile_e164, self::NOTICE);
            }
        });
    }
}
