<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two-person grant of a sensitive role (owner decision HAG-87, 2026-12-09; security review sec-p6 M-1). FINANCE_OFFICER and SUPER_ADMIN are not
 * granted by one SUPER_ADMIN, and SUPER_ADMIN is not removed by one (sec-financegrant H-1): one asks, a different one approves within 72 hours. This table is the request and its outcome. PostgreSQL enforces: one open
 * request per person and role, nobody requests a role for themselves, the approver is neither the requester nor the grantee, a cancel is by
 * the requester and a reject is by someone else, a decision has its time (and a reason for reject and cancel), an approval is earlier than
 * the request's expiry, the terms never change, and a decided request is final. Rows are never deleted. The grant itself is made by the
 * application (RoleGrantRequests) in the same transaction as the approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_grant_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('target_user_id')->constrained('users')->restrictOnDelete();
            $table->string('role', 30);
            $table->string('action', 10)->default('GRANT');
            $table->string('status', 10)->default('PENDING');
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('request_reason', 1000);
            $table->timestampTz('expires_at');
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_reason', 1000)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'expires_at']);
            $table->index(['target_user_id', 'created_at']);
            $table->index(['created_at', 'id']);
        });
        DB::statement("ALTER TABLE role_grant_requests ADD CONSTRAINT role_grant_requests_values_check CHECK (
            ((action = 'GRANT' AND role IN ('FINANCE_OFFICER', 'SUPER_ADMIN')) OR (action = 'REVOKE' AND role = 'SUPER_ADMIN'))
            AND status IN ('PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'EXPIRED')
            AND requested_by <> target_user_id
            AND expires_at > created_at)");
        DB::statement("ALTER TABLE role_grant_requests ADD CONSTRAINT role_grant_requests_state_check CHECK (
            (status = 'PENDING' AND decided_by IS NULL AND decided_at IS NULL AND decision_reason IS NULL)
            OR (status = 'EXPIRED' AND decided_by IS NULL AND decided_at IS NOT NULL AND decision_reason IS NULL)
            OR (status = 'APPROVED' AND decided_by IS NOT NULL AND decided_at IS NOT NULL AND decided_by <> requested_by AND decided_by <> target_user_id AND decided_at < expires_at)
            OR (status = 'REJECTED' AND decided_by IS NOT NULL AND decided_at IS NOT NULL AND decided_by <> requested_by AND decision_reason IS NOT NULL)
            OR (status = 'CANCELLED' AND decided_by IS NOT NULL AND decided_at IS NOT NULL AND decided_by = requested_by AND decision_reason IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX uq_role_grant_requests_one_pending ON role_grant_requests (target_user_id, role) WHERE status = 'PENDING'");
        DB::statement('CREATE TRIGGER role_grant_requests_terms_fixed BEFORE UPDATE OF id, target_user_id, role, action, requested_by, request_reason, expires_at, created_at OR DELETE
            ON role_grant_requests FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_role_grant_request_reopen() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF OLD.status <> 'PENDING' THEN
                    RAISE EXCEPTION 'role_grant_requests % is final (%)', OLD.id, OLD.status USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER role_grant_requests_final BEFORE UPDATE ON role_grant_requests FOR EACH ROW EXECUTE FUNCTION forbid_role_grant_request_reopen()');

        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE DELETE, TRUNCATE ON role_grant_requests FROM "'.str_replace('"', '""', $appRole).'"');
        }
    }

    /** Development only: the requests are the evidence of who allowed a sensitive grant, so a database that holds any refuses to roll back. */
    public function down(): void
    {
        if (Schema::hasTable('role_grant_requests') && DB::table('role_grant_requests')->exists()) {
            throw new RuntimeException('Refusing to roll back: role grant requests exist and are part of the audit trail.');
        }
        Schema::dropIfExists('role_grant_requests');
        DB::statement('DROP FUNCTION IF EXISTS forbid_role_grant_request_reopen()');
    }
};
