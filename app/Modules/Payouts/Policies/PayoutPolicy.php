<?php

namespace App\Modules\Payouts\Policies;

use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Services\PayoutScope;
use App\Modules\Users\Models\User;

/** Reading payouts: `payouts.view` at its scope (rbac-permissions.md §5): global roles all, a doctor their own. */
final class PayoutPolicy
{
    public function __construct(private readonly PayoutScope $scope) {}

    public function viewAny(User $user): bool
    {
        return $this->scope->isGlobal($user, 'payouts.view') || $this->scope->doctorId($user, 'payouts.view') !== null;
    }

    public function view(User $user, DoctorPayout $payout): bool
    {
        return $this->scope->isGlobal($user, 'payouts.view') || $this->scope->doctorId($user, 'payouts.view') === $payout->doctor_profile_id;
    }

    /** A doctor's destination account and balance: platform finance roles only. A doctor has no way to set or read it in this slice. */
    public function viewDoctorAccount(User $user): bool
    {
        return $this->scope->isGlobal($user, 'payouts.view');
    }
}
