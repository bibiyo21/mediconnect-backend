<?php

use App\Modules\Appointments\Jobs\ExpireRescheduleProposals;
use App\Modules\Appointments\Jobs\ExpireUnansweredBookings;
use App\Modules\Payments\Jobs\ReconcilePayments;
use App\Modules\Scheduling\Jobs\ExpireSlotReservations;
use App\Modules\WalkIns\Jobs\PruneFailedHints;
use App\Modules\WalkIns\Jobs\PurgeGuestWalkInPii;
use Illuminate\Support\Facades\Schedule;

/*
 * Scheduled tasks (run by the scheduler container: php artisan schedule:work).
 */
Schedule::command('outbox:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('idempotency:purge')->hourly()->withoutOverlapping();
// Idempotent: creates the next months' audit partitions if missing, and fails loudly
// if rows ever landed in the default partition.
Schedule::command('audit:partitions')->dailyAt('01:15')->withoutOverlapping();
Schedule::command('hmo:scan-duplicates')->dailyAt('03:00')->withoutOverlapping(); // queues pairs for review, never merges
Schedule::command('accounts:anonymize-deleted')->dailyAt('02:30')->withoutOverlapping(); // D-38
// Search counts (doctors per clinic and specialty) drift slowly; a nightly rebuild corrects them (§12.3).
Schedule::command('search:partitions')->dailyAt('01:20')->withoutOverlapping(); // 13-month retention
// hmo_keys carry dates (7B-1): rebuild after midnight so acceptance that starts or ends shows the same day.
Schedule::command('search:rebuild doctors')->dailyAt('00:05')->timezone('Asia/Manila')->withoutOverlapping();
Schedule::command('search:rebuild specialties')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('search:rebuild clinics')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('search:rebuild hmos')->dailyAt('03:20')->withoutOverlapping();
// Availability horizon (Phase 4, §24 GenerateAvailabilitySlots): every scheduled doctor, nightly.
Schedule::command('availability:generate')->dailyAt('02:30')->withoutOverlapping();
// Expired holds back to open slots (Phase 4, §24 ExpireSlotReservations).
Schedule::job(new ExpireSlotReservations)->everyMinute();
// Reschedule proposals nobody answered (D-22b).
Schedule::job(new ExpireRescheduleProposals)->everyMinute();
// Bookings the clinic did not approve or decline in time (booking fees increment 6).
Schedule::job(new ExpireUnansweredBookings)->everyMinute();
// Role grant requests nobody decided within 72 hours (HAG-87): closed and audited. Every decision also checks the time itself.
Schedule::command('rbac:expire-grant-requests')->everyMinute()->withoutOverlapping();
// Clinic team invitations past 14 days (HAG-125): closed, audited, stored address dropped. Every accept checks the time itself.
Schedule::command('clinics:expire-member-invitations')->hourly()->withoutOverlapping();
// Unfinished payments, and webhook or refund work whose job was lost (6.2, §14.4).
Schedule::job(new ReconcilePayments)->everyFiveMinutes();
// Guest walk-in data (A5, plan Q6): names, phones, typed HMO names and priority notes are cleared after the retention period.
Schedule::job(new PurgeGuestWalkInPii)->dailyAt('03:30');
// Failed walk-in realtime hints older than a day (M-1): allowlisted classes only, never a global prune.
Schedule::job(new PruneFailedHints)->dailyAt('03:45');
// Automatic check-out (increment 5.8, D-L): a forgotten check-out after the clinic closes, or from an earlier day. HOLD only, never cancels.
Schedule::command('presence:auto-checkout')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
// Past-day walk-in queues (increment 5.8, D-O). Hourly, so each location's local midnight is covered; idempotent per queue.
Schedule::command('walkins:close-past-days')->hourlyAt(15)->withoutOverlapping()->onOneServer();
// In-app notifications past their retention period (6M-6).
Schedule::command('notifications:purge')->dailyAt('03:50')->withoutOverlapping();
// Realtime sweep (increment 5.6-0): closes sockets whose authorization or credential ended without a
// terminate call. A command, not a queued job, so each tick starts with no stale model or permission state.
Schedule::command('realtime:reconcile')->everyMinute()->withoutOverlapping(5)->onOneServer()->runInBackground();
