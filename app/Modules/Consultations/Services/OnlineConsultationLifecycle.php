<?php

namespace App\Modules\Consultations\Services;

use App\Modules\Appointments\Contracts\ConsultationVisits;
use App\Modules\Appointments\DTOs\VisitState;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Consultations\Contracts\ActiveConsultations;
use App\Modules\Consultations\Enums\ConsultationStatus;
use App\Modules\Consultations\Exceptions\ConsultationRefused;
use App\Modules\Consultations\Models\Consultation;
use App\Modules\Presence\Contracts\PresenceVisibility;
use App\Modules\Users\Models\User;
use App\Modules\Video\Contracts\VideoRooms;
use App\Shared\Contracts\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Start, end, interrupt and resume of an appointment's consultation (increment 8-2). Lock order: the appointment (with its hold), then the
 * consultation, then its room. Each move changes both statuses in one transaction; a repeat of a move that happened writes nothing, so the
 * appointment is COMPLETED, and the doctor's payout wait starts, exactly once. Walk-ins never come here.
 *
 * Start and resume work only while joining is open (D-46: from 15 minutes before to 30 minutes after the planned end). End is never refused
 * afterwards, but not before the booked start: a visit cannot have happened yet and a completed appointment has no refund path.
 *
 * Called by ConsultationLifecycle inside its transaction.
 */
final class OnlineConsultationLifecycle
{
    public function __construct(
        private readonly ConsultationVisits $visits,
        private readonly ActiveConsultations $active,
        private readonly ConsultationsConfig $config,
        private readonly VideoRooms $rooms,
        private readonly RecordsAudit $audit,
        private readonly PresenceVisibility $visibility,
        private readonly Clock $clock,
    ) {}

    public function start(User $actor, Consultation $outer): Consultation
    {
        [$visit, $consultation] = $this->lock($outer);
        if ($consultation->status === ConsultationStatus::InProgress) {
            return $consultation;
        }
        $this->assertStatus($consultation, [ConsultationStatus::Scheduled, ConsultationStatus::WaitingRoom]);
        $this->assertVisit($visit, [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn]);
        $this->assertMayRun($visit, $consultation);

        $consultation->forceFill(['status' => ConsultationStatus::InProgress, 'started_at' => $this->clock->now()])->save();
        $this->visits->started((string) $consultation->appointment_id, $actor);

        return $this->done($consultation, 'consultations.started');
    }

    public function end(User $actor, Consultation $outer): Consultation
    {
        [$visit, $consultation] = $this->lock($outer);
        if ($consultation->status === ConsultationStatus::Completed) {
            return $consultation;
        }
        $this->assertStatus($consultation, [ConsultationStatus::InProgress, ConsultationStatus::Interrupted]);
        $this->assertVisit($visit, [AppointmentStatus::InProgress, AppointmentStatus::Interrupted]);
        $now = $this->clock->now();
        if ($now->lt($visit->startsAt)) {
            throw ConsultationRefused::outsideWindow('before_start');
        }

        $duration = max(0, $now->getTimestamp() - ($consultation->started_at ?? $now)->getTimestamp());
        $consultation->forceFill(['status' => ConsultationStatus::Completed, 'ended_at' => $now, 'duration_seconds' => $duration])->save();
        $this->rooms->end($consultation->id);
        $this->visits->completed((string) $consultation->appointment_id, $actor);

        return $this->done($consultation, 'consultations.ended', ['duration_seconds' => $duration]);
    }

    public function interrupt(User $actor, Consultation $outer): Consultation
    {
        [$visit, $consultation] = $this->lock($outer);
        if ($consultation->status === ConsultationStatus::Interrupted) {
            return $consultation;
        }
        $this->assertStatus($consultation, [ConsultationStatus::InProgress]);
        $this->assertVisit($visit, [AppointmentStatus::InProgress]);

        $consultation->forceFill(['status' => ConsultationStatus::Interrupted])->save();
        $this->visits->interrupted((string) $consultation->appointment_id, $actor);

        return $this->done($consultation, 'consultations.interrupted');
    }

    public function resume(User $actor, Consultation $outer): Consultation
    {
        [$visit, $consultation] = $this->lock($outer);
        if ($consultation->status === ConsultationStatus::InProgress) {
            return $consultation;
        }
        $this->assertStatus($consultation, [ConsultationStatus::Interrupted]);
        $this->assertVisit($visit, [AppointmentStatus::Interrupted]);
        $this->assertMayRun($visit, $consultation);

        $consultation->forceFill(['status' => ConsultationStatus::InProgress])->save();
        $this->visits->started((string) $consultation->appointment_id, $actor);

        return $this->done($consultation, 'consultations.resumed');
    }

    /** @return array{0: VisitState, 1: Consultation} */
    private function lock(Consultation $outer): array
    {
        $visit = $this->visits->lock((string) $outer->appointment_id);

        return [$visit, Consultation::query()->whereKey($outer->id)->lockForUpdate()->firstOrFail()];
    }

    /** @param list<ConsultationStatus> $allowed */
    private function assertStatus(Consultation $consultation, array $allowed): void
    {
        if (! in_array($consultation->status, $allowed, true)) {
            throw ConsultationRefused::invalidTransition($consultation->status->value);
        }
    }

    /** @param list<AppointmentStatus> $allowed */
    private function assertVisit(VisitState $visit, array $allowed): void
    {
        if (! in_array($visit->status, $allowed, true)) {
            throw ConsultationRefused::invalidTransition($visit->status->value);
        }
    }

    /** No presence check: doctors do not check in for online work yet (D-28 is not built). */
    private function assertMayRun(VisitState $visit, Consultation $consultation): void
    {
        $now = $this->clock->now();
        if ($now->lt($this->config->joinOpens($visit->startsAt))) {
            throw ConsultationRefused::outsideWindow('too_early');
        }
        if ($now->gt($this->config->joinCloses($visit->endsAt))) {
            throw ConsultationRefused::outsideWindow('window_closed');
        }
        if (DB::table('doctor_profiles')->where('id', $consultation->doctor_profile_id)->value('onboarding_status') !== 'ACTIVE') {
            throw ConsultationRefused::notAvailable('doctor_not_active');
        }
        if ($this->active->inProgressFor($consultation->doctor_profile_id) !== null) {
            throw ConsultationRefused::activeConsultation();
        }
    }

    /** @param array<string, int> $changes */
    private function done(Consultation $consultation, string $event, array $changes = []): Consultation
    {
        $this->audit->record($event, 'consultation', $consultation->id, ['appointment_id' => $consultation->appointment_id, ...$changes]);
        $doctorId = $consultation->doctor_profile_id;
        DB::afterCommit(fn () => $this->visibility->forgetPublic($doctorId));

        return $consultation;
    }
}
