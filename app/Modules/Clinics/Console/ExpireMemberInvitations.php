<?php

namespace App\Modules\Clinics\Console;

use App\Modules\Clinics\Services\MemberInvitations;
use Illuminate\Console\Command;

/** Closes clinic invitations past their lifetime and drops the stored address (HAG-125). Safe to run at any time; scheduled hourly. */
final class ExpireMemberInvitations extends Command
{
    protected $signature = 'clinics:expire-member-invitations';

    protected $description = 'Expire clinic member invitations nobody accepted in time';

    public function handle(MemberInvitations $invitations): int
    {
        $this->info('Expired '.$invitations->expireDue().' invitation(s).');

        return self::SUCCESS;
    }
}
