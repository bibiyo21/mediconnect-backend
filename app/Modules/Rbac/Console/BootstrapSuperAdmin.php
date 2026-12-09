<?php

namespace App\Modules\Rbac\Console;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Rbac\Services\RoleGrantNotices;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes an existing active account a SUPER_ADMIN from the shell (sec-financegrant H-1). The API never grants SUPER_ADMIN in one step, and a
 * request needs a second SUPER_ADMIN to approve it, so the first two SUPER_ADMINs can only come from here. The command refuses once two active
 * SUPER_ADMINs exist: from then on, every new SUPER_ADMIN goes through POST /admin/role-grant-requests. Shell access is the operator's control
 * (docs/security.md); every use is audited as a platform action, with the OS user and host that ran it and the optional --operator
 * (review-complete-grant A-L1), and every active SUPER_ADMIN gets the generic "Privileged access changed" notice.
 */
final class BootstrapSuperAdmin extends Command
{
    /** Two is the smallest number of SUPER_ADMINs that can approve each other's requests. */
    public const MAX_ACTIVE = 2;

    protected $signature = 'rbac:bootstrap-super-admin {email : The account to promote} {--reason= : Why, kept in the audit log (required)} {--operator= : Who is running this (name or ticket), kept in the audit log}';

    protected $description = 'Make an account SUPER_ADMIN while fewer than two active SUPER_ADMINs exist (first set-up or recovery)';

    public function handle(RoleAssignment $roles, RecordsAudit $audit, RoleGrantNotices $notices): int
    {
        $reason = trim((string) $this->option('reason'));
        if (mb_strlen($reason) < 5) {
            $this->error('Give a --reason of at least 5 characters.');

            return self::INVALID;
        }

        try {
            $done = DB::transaction(function () use ($roles, $audit, $notices, $reason) {
                // Serialise bootstraps: two shells at once cannot both pass the count below.
                DB::statement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['rbac:bootstrap-super-admin']);
                $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->lockForUpdate()->first();
                if (! $user instanceof User || $user->status !== UserStatus::Active) {
                    $this->error('No active account has that email.');

                    return false;
                }
                if ($user->hasRole(Role::SuperAdmin->value)) {
                    $this->info('The account is already a SUPER_ADMIN.');

                    return true;
                }
                $active = User::role(Role::SuperAdmin->value)->where('status', UserStatus::Active->value)->count();
                if ($active >= self::MAX_ACTIVE) {
                    $this->error("There are already {$active} active SUPER_ADMINs. Use POST /admin/role-grant-requests; a second SUPER_ADMIN must approve.");

                    return false;
                }
                $roles->assignApproved($user, Role::SuperAdmin); // refuses ADMIN or FINANCE_OFFICER holders (D-32, M-2)
                $audit->record('rbac.super_admin_bootstrapped', 'user', $user->id, ['role' => Role::SuperAdmin->value, 'reason' => $reason, ...$this->ranBy()], system: true);
                /** @var list<string> $admins */
                $admins = User::role(Role::SuperAdmin->value)->where('status', UserStatus::Active->value)->where('users.id', '<>', $user->id)->pluck('users.id')->all();
                $notices->approvedToAdmins($admins, null);

                return true;
            });
        } catch (Throwable $e) {
            $this->error('Refused: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($done) {
            $this->info('The account is a SUPER_ADMIN. It must enrol MFA before it can use the admin console.');
        }

        return $done ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Where the command ran: the effective OS user of this process (not the file owner get_current_user() reports), the host, and what the
     * operator typed. The audit row has no actor, so this is the only trace of who did it.
     *
     * @return array{os_user: string, host: string, operator: string|null}
     */
    private function ranBy(): array
    {
        $account = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
        $osUser = is_array($account) ? $account['name'] : (getenv('USER') ?: get_current_user());
        $operator = mb_substr(trim((string) $this->option('operator')), 0, 100);

        return ['os_user' => $osUser, 'host' => (string) gethostname(), 'operator' => $operator === '' ? null : $operator];
    }
}
