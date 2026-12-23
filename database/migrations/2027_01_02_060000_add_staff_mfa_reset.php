<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 6P-4: an administrator resets a staff member's two-step sign-in. `mfa_factors.reset_at` says enrolment is owed until a new factor is
 * confirmed, also for a role that does not require one. For a FINANCE_OFFICER or SUPER_ADMIN account the reset is a two-person request in
 * role_grant_requests (action MFA_RESET, role = the role the account holds); one open request per account, role and action.
 */
return new class extends Migration
{
    private const BEFORE = "((action = 'GRANT' AND role IN ('FINANCE_OFFICER', 'SUPER_ADMIN')) OR (action = 'REVOKE' AND role = 'SUPER_ADMIN'))";

    private const AFTER = "((action IN ('GRANT', 'MFA_RESET') AND role IN ('FINANCE_OFFICER', 'SUPER_ADMIN')) OR (action = 'REVOKE' AND role = 'SUPER_ADMIN'))";

    public function up(): void
    {
        Schema::table('mfa_factors', fn (Blueprint $table) => $table->timestampTz('reset_at')->nullable());
        $this->requests(self::AFTER, 'target_user_id, role, action');
    }

    /** Fails while a reset request exists: the requests are part of the audit trail and are never deleted. */
    public function down(): void
    {
        $this->requests(self::BEFORE, 'target_user_id, role');
        Schema::table('mfa_factors', fn (Blueprint $table) => $table->dropColumn('reset_at'));
    }

    private function requests(string $kinds, string $openKey): void
    {
        DB::statement('ALTER TABLE role_grant_requests DROP CONSTRAINT role_grant_requests_values_check');
        DB::statement("ALTER TABLE role_grant_requests ADD CONSTRAINT role_grant_requests_values_check CHECK (
            {$kinds}
            AND status IN ('PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'EXPIRED')
            AND requested_by <> target_user_id
            AND expires_at > created_at)");
        DB::statement('DROP INDEX uq_role_grant_requests_one_pending');
        DB::statement("CREATE UNIQUE INDEX uq_role_grant_requests_one_pending ON role_grant_requests ({$openKey}) WHERE status = 'PENDING'");
    }
};
