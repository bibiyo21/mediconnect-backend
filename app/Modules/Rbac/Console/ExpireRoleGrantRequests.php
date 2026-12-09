<?php

namespace App\Modules\Rbac\Console;

use App\Modules\Rbac\Services\RoleGrantRequests;
use Illuminate\Console\Command;

/** Closes role grant requests nobody decided within 72 hours and audits each expiry (HAG-87). Safe to run at any time; scheduled every minute. */
final class ExpireRoleGrantRequests extends Command
{
    protected $signature = 'rbac:expire-grant-requests';

    protected $description = 'Expire role grant requests that no second SUPER_ADMIN decided in time';

    public function handle(RoleGrantRequests $requests): int
    {
        $this->info('Expired '.$requests->expireDue().' request(s).');

        return self::SUCCESS;
    }
}
