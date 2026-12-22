<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Authentication\Models\PersonalAccessToken;
use App\Modules\Authentication\Models\UserDevice;
use App\Modules\Notifications\Http\Requests\RegisterDeviceTokenRequest;
use App\Modules\Notifications\Services\DeviceTokens;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The push token of the phone this request comes from. The device is the one of the access token, so a client cannot
 * name another device. Browsers have no push token.
 */
final class DeviceTokenController
{
    /**
     * Register or replace this device's push token. The token is never returned.
     */
    public function store(RegisterDeviceTokenRequest $request, DeviceTokens $tokens): JsonResponse
    {
        [$userId, $deviceId] = $this->nativeDevice($request);

        if (! $tokens->register($userId, $deviceId, (string) $request->string('provider'), (string) $request->string('token'))) {
            throw $this->notNative();
        }

        return ApiResponse::success(message: 'Push notifications are on for this device.');
    }

    /**
     * Remove this device's push token. Repeating it changes nothing.
     */
    public function destroy(Request $request, DeviceTokens $tokens): JsonResponse
    {
        [, $deviceId] = $this->nativeDevice($request);
        $tokens->forgetDevices([$deviceId]);

        return ApiResponse::success(message: 'Push notifications are off for this device.');
    }

    /** @return array{string, string} user id and device id */
    private function nativeDevice(Request $request): array
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        $device = $token instanceof PersonalAccessToken && $token->user_device_id !== null
            ? UserDevice::where('user_id', $user->id)->whereKey($token->user_device_id)->whereNull('revoked_at')->first()
            : null;

        if ($device === null || $device->platform->value === 'WEB') {
            throw $this->notNative();
        }

        return [$device->user_id, $device->id];
    }

    private function notNative(): ValidationException
    {
        return ValidationException::withMessages(['device' => 'Push notifications are set up from the signed-in mobile app.']);
    }
}
