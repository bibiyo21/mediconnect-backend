<?php

namespace App\Modules\Authentication\Services;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Asking a signed-in person for the current password again. A wrong one leaves a security event (review 6P-2 s-3). */
final class CurrentPassword
{
    public function __construct(private readonly RecordsSecurityEvents $securityEvents) {}

    /** Call outside a transaction, so the event survives the refusal. */
    public function confirm(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            $this->securityEvents->record(SecurityEventType::PasswordCheckFailed, $user->id);

            throw ValidationException::withMessages(['current_password' => ['The password is incorrect.']]);
        }
    }
}
