<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Presence\Contracts\CheckOutAbsence;
use App\Modules\Scheduling\Contracts\OfferedTimes;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Clears `needs_rescheduling`, and with it the D-22a right, once the clinic or doctor has undone their change (owner, 2026-12-09).
 *
 * Causes are not remembered (one open task per appointment hides later ones); every one is re-read from current data: a blocking exception
 * or a schedule that no longer offers the time, and a check-out not followed by a check-in. Each appointment has its own transaction and
 * takes only its row lock, so a patient's cancel or move that got there first wins, and a flag writer that comes later flags again.
 */
final class UndoneChanges
{
    /** The task reasons of the three flag writers, each of whose causes causeRemains() can re-read. A new writer adds its cause there first. */
    private const KNOWN_REASONS = ['EXCEPTION_ADDED', 'SCHEDULE_CHANGE', 'DOCTOR_CHECKOUT'];

    /** Not IN_PROGRESS or later: a started consultation is left alone. */
    private const WAITING = [AppointmentStatus::PendingPayment, AppointmentStatus::PendingConfirmation, AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn];

    public function __construct(
        private readonly OfferedTimes $times,
        private readonly CheckOutAbsence $absence,
        private readonly RecordsAudit $audit,
        private readonly AppointmentNotices $notices,
    ) {}

    /** @return int flags cleared */
    public function clearFor(string $doctorProfileId): int
    {
        $cleared = 0;
        foreach ($this->flagged()->where('doctor_profile_id', $doctorProfileId)->orderBy('id')->pluck('id') as $id) {
            $cleared += LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->clear((string) $id)) ? 1 : 0;
        }

        return $cleared;
    }

    private function clear(string $appointmentId): bool
    {
        // Re-judged on the locked row: cancelled, moved, started or already cleared meanwhile means nothing to do.
        $appointment = $this->flagged()->whereKey($appointmentId)->lockForUpdate()->first();
        if ($appointment === null || ! $this->flaggedByKnownWriter($appointment->id) || $this->causeRemains($appointment)) {
            return false;
        }
        $now = CarbonImmutable::now();
        $appointment->forceFill(['needs_rescheduling' => false, 'updated_at' => $now])->save();
        DB::table('rescheduling_tasks')->where('appointment_id', $appointment->id)->where('status', '<>', 'RESOLVED')
            ->update(['status' => 'RESOLVED', 'resolution' => 'CHANGE_UNDONE', 'resolved_at' => $now, 'updated_at' => $now]);
        $this->audit->record('appointments.rescheduling_flag_cleared', 'appointment', $appointment->id, ['reason' => 'CHANGE_UNDONE'], system: true);
        // Not to someone still waiting for the clinic: nothing has been agreed yet (review book6 A-3).
        if ($appointment->status !== AppointmentStatus::PendingConfirmation->value) {
            $this->notices->originalTimeStands($appointment);
        }

        return true;
    }

    /** A flag with no open task from a known writer (set by hand, or by a writer added later) is kept: its cause cannot be checked. */
    private function flaggedByKnownWriter(string $appointmentId): bool
    {
        return DB::table('rescheduling_tasks')->where('appointment_id', $appointmentId)->where('status', '<>', 'RESOLVED')
            ->whereIn('reason', self::KNOWN_REASONS)->exists();
    }

    private function causeRemains(Appointment $appointment): bool
    {
        $location = $appointment->getAttribute('clinic_location_id');

        return ! $this->times->offers($appointment->doctor_profile_id, (string) $appointment->getAttribute('doctor_service_mode_id'), $location,
            $appointment->starts_at, $appointment->ends_at, $appointment->timezone)
            || ($location !== null && $this->absence->stillAway($appointment->doctor_profile_id, (string) $location, $appointment->starts_at, $appointment->ends_at, $appointment->timezone));
    }

    /** @return Builder<Appointment> */
    private function flagged(): Builder
    {
        return Appointment::query()->where('needs_rescheduling', true)->where('starts_at', '>', CarbonImmutable::now())
            ->whereIn('status', array_map(fn (AppointmentStatus $s) => $s->value, self::WAITING));
    }
}
