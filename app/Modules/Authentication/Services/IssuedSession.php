<?php

namespace App\Modules\Authentication\Services;

use App\Modules\Authentication\Models\UserDevice;
use Carbon\CarbonImmutable;

final readonly class IssuedSession
{
    public function __construct(
        public UserDevice $device,
        public bool $web,
        public bool $fullAccess,
        public ?string $accessToken = null,
        public ?CarbonImmutable $accessTokenExpiresAt = null,
        public ?string $refreshToken = null,
        public ?CarbonImmutable $refreshTokenExpiresAt = null,
        public bool $signInAgain = false,
    ) {}

    /**
     * `tokens` only for a client without a session cookie (an app); a web client gets the cookie and no key.
     *
     * @return array{device_id: string, mfa: array{setup_required: bool, setup_url: string|null}, tokens?: array{token_type: 'Bearer', access_token: string|null, access_token_expires_at: string|null, refresh_token: string|null, refresh_token_expires_at: string|null}}
     */
    public function toArray(): array
    {
        // A renewal limited for an account that already has two-step sign-in says `setup_required: false` and gives no refresh
        // token: the person signs in again.
        $setupRequired = ! $this->fullAccess && ! $this->signInAgain;

        $data = [
            'device_id' => $this->device->id,
            // `setup_url`: where to set two-step sign-in up, when it is required and the address is configured.
            'mfa' => ['setup_required' => $setupRequired, 'setup_url' => $setupRequired ? config('authentication.mfa.setup_url') : null],
        ];

        if (! $this->web) {
            $data['tokens'] = [
                'token_type' => 'Bearer',
                'access_token' => $this->accessToken,
                'access_token_expires_at' => $this->accessTokenExpiresAt?->toIso8601ZuluString(),
                'refresh_token' => $this->refreshToken,
                'refresh_token_expires_at' => $this->refreshTokenExpiresAt?->toIso8601ZuluString(),
            ];
        }

        return $data;
    }
}
