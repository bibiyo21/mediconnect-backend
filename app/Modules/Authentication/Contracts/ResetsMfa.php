<?php

namespace App\Modules\Authentication\Contracts;

use App\Modules\Users\Models\User;

interface ResetsMfa
{
    public function isEnrolled(User $user): bool;

    /**
     * Removes the account's authenticator and recovery codes, ends all its sessions and owes a new enrolment at the next sign-in; the
     * person is told. Call inside a transaction that holds the user's row lock, after deciding that the caller may do this.
     */
    public function reset(User $user): void;
}
