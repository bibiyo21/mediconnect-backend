<?php

namespace App\Modules\Authentication\Services;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Authentication\Contracts\ResetsMfa;
use App\Modules\Authentication\Models\MfaFactor;
use App\Modules\Users\Models\User;
use PragmaRX\Google2FA\Google2FA;

final class MfaReset implements ResetsMfa
{
    private const NOTICE = 'Two-step verification on your MediConnect account was reset and you were signed out. Set it up again at your next sign-in. If you did not expect this, contact your administrator.';

    public function __construct(
        private readonly MfaService $mfa,
        private readonly DeviceRevocation $revocation,
        private readonly RecordsSecurityEvents $securityEvents,
        private readonly Google2FA $google2fa,
    ) {}

    public function isEnrolled(User $user): bool
    {
        return $this->mfa->isEnrolled($user);
    }

    public function reset(User $user): void
    {
        $factor = MfaFactor::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
        // The old secret is overwritten, not kept. A real base32 key: a code confirmed against it is refused, not a 500 (6P-4 n-1).
        $factor->forceFill(['secret_encrypted' => $this->google2fa->generateSecretKey(32), 'confirmed_at' => null, 'recovery_codes_hashed' => null, 'last_used_timestep' => null, 'reset_at' => now()])->save();
        $this->revocation->revokeEverything($user);
        $this->securityEvents->record(SecurityEventType::MfaReset, $user->id);
        $url = config('authentication.mfa.setup_url');
        $this->mfa->notifyOwner($user, $url === null ? self::NOTICE : self::NOTICE.' Set it up here: '.$url);
    }
}
