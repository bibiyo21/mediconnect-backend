<?php

namespace App\Modules\Authentication\Console;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Patients\Contracts\PatientProfiles;
use App\Modules\Users\Contracts\Accounts;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Anonymises accounts whose deletion grace period has ended (D-38). Runs daily;
 * safe to rerun: each account is handled once, inside its own transaction,
 * and only while the request is still pending. An account that fails is reported and skipped,
 * and the command then ends with a failure code.
 */
final class AnonymizeDeletedAccounts extends Command
{
    protected $signature = 'accounts:anonymize-deleted';

    protected $description = 'Anonymise accounts whose deletion grace period has ended';

    public function handle(Accounts $accounts, PatientProfiles $patients, RecordsSecurityEvents $events): int
    {
        $cutoff = now()->subDays((int) config('mediconnect.account_deletion_grace_days'));
        $count = $failed = 0;

        $due = User::whereNotNull('deletion_requested_at')->whereNull('anonymized_at')->where('deletion_requested_at', '<=', $cutoff)
            ->orderBy('deletion_requested_at')->orderBy('id')->pluck('id');
        foreach ($due as $id) {
            try {
                $count += DB::transaction(function () use ($id, $accounts, $patients, $events, $cutoff): int {
                    // Re-read under lock: a sign-in may have cancelled the request meanwhile.
                    $user = User::whereKey($id)->lockForUpdate()->first();
                    if ($user === null || $user->anonymized_at !== null || $user->deletion_requested_at === null || $user->deletion_requested_at->greaterThan($cutoff)) {
                        return 0;
                    }

                    $patients->anonymizeForAccount($user);
                    $accounts->anonymize($user);
                    $events->record(SecurityEventType::AccountAnonymized, $user->id);

                    return 1;
                });
            } catch (Throwable $e) {
                // One account must not keep the others waiting another night; it is tried again on the next run.
                report($e);
                $failed++;
            }
        }

        $this->info("Anonymised {$count} account(s).");
        if ($failed > 0) {
            $this->error("{$failed} account(s) could not be anonymised.");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
