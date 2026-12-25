<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Models\RescheduleProposal;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Staff reschedule with the patient's consent (D-22b). The doctor or clinic proposes a time, which is held for up to 24 hours (less for a
 * near time, see SlotHolds). Only the patient or an authorized guardian can accept, only while the proposer still has standing, and
 * acceptance is the 6.3 move; one made after the free-cancel cutoff does not reopen it. Decline, withdrawal and silence change nothing.
 * Lock order: hold, appointment, proposal, slot.
 */
final class RescheduleProposals
{
    private const HOURS = 24;

    public function __construct(
        private readonly AppointmentAccess $access,
        private readonly AppointmentStateMachine $states,
        private readonly AppointmentRescheduling $rescheduling,
        private readonly AppointmentNotices $notices,
        private readonly BookableSlots $slots,
        private readonly RecordsAudit $audit,
    ) {}

    /** The doctor or clinic capacity in which the user may propose or withdraw; null for the patient's own side and everyone else. */
    public function providerParty(User $user, Appointment $appointment): ?CancellationParty
    {
        // Someone who can answer for the patient moves it as the patient: proposing and then accepting would skip the paid window.
        if ($this->access->mayActForPatient($user, $appointment->patient_profile_id)) {
            return null;
        }

        return $this->access->providerParty($user, $appointment, 'appointments.reschedule');
    }

    /** A doctor whose assignment at the location ended no longer offers times there. */
    public function mayPropose(CancellationParty $party, Appointment $appointment): bool
    {
        return $party !== CancellationParty::Doctor || $appointment->clinic_location_id === null || $this->access->doctorStillAssigned($appointment);
    }

    /** Whether the person who proposed could still propose now: membership, assignment, role and account may have ended since. */
    public function proposerStillStands(Appointment $appointment, RescheduleProposal $proposal): bool
    {
        $proposer = User::query()->find($proposal->proposed_by_user_id);
        $party = $proposer !== null && $proposer->isActive() ? $this->providerParty($proposer, $appointment) : null;

        return $party !== null && $this->mayPropose($party, $appointment);
    }

    public function propose(string $appointmentId, string $slotId, User $actor): Appointment
    {
        return $this->locked($appointmentId, null, function (Appointment $appointment) use ($slotId, $actor) {
            $party = $this->provider($actor, $appointment);
            if (! $this->mayPropose($party, $appointment)) {
                abort(403, 'You are not allowed to do this.');
            }
            $refusal = AppointmentRescheduling::refusal($appointment, window: false);
            if ($refusal !== null) {
                throw new InvalidAppointmentTransition($refusal[1], $refusal[0]);
            }
            $open = RescheduleProposal::query()->where('appointment_id', $appointment->id)->where('status', 'PENDING')->lockForUpdate()->first();
            if ($open !== null) {
                if ($open->expires_at->gt(CarbonImmutable::now())) {
                    throw new InvalidAppointmentTransition('A new time is already waiting for the patient. Withdraw it before proposing another.', 'proposal_open');
                }
                $this->states->closeProposal($open, 'EXPIRED', null);
            }

            $hold = $this->slots->holdForProposal($slotId, $appointment->patient_profile_id, $appointment->id, $actor,
                CarbonImmutable::now()->addHours(self::HOURS), $appointment->starts_at);
            $slot = $this->slots->lockForBooking($slotId);
            $this->rescheduling->assertSameTerms($appointment, $slot);

            $proposal = new RescheduleProposal;
            $proposal->forceFill([
                'appointment_id' => $appointment->id, 'reservation_id' => $hold['id'], 'proposed_by_user_id' => $actor->id,
                'proposed_by_party' => $party->value, 'status' => 'PENDING', 'expires_at' => $hold['expires_at'],
            ])->save();
            $this->audit->record('appointments.reschedule_proposed', 'appointment', $appointment->id, [
                'proposal_id' => $proposal->id, 'party' => $party->value,
                'from_starts_at' => $appointment->starts_at->utc()->toIso8601ZuluString(), 'to_starts_at' => $slot->startsAt->utc()->toIso8601ZuluString(),
            ]);
            $this->notices->rescheduleProposed($appointment);
        });
    }

    public function accept(string $appointmentId, string $proposalId, User $actor): Appointment
    {
        $lapsed = false;
        $appointment = $this->locked($appointmentId, $proposalId, function (Appointment $appointment, ?AppointmentSlotReservation $hold) use ($proposalId, $actor, &$lapsed) {
            $this->rescheduling->assertPatient($actor, $appointment);
            $proposal = $this->pending($appointment, $proposalId);
            // The paid window guards a patient's own move; here the provider asked (D-22b).
            $refusal = AppointmentRescheduling::refusal($appointment, window: false);
            if ($refusal !== null || $hold === null) {
                throw new InvalidAppointmentTransition($refusal[1] ?? 'This proposal is closed.', $refusal[0] ?? 'proposal_closed');
            }
            if (! $this->proposerStillStands($appointment, $proposal)) {
                // Committed, so the time is given back; the refusal is thrown after the transaction.
                $this->states->closeProposal($proposal, 'SUPERSEDED', null);
                $lapsed = true;

                return;
            }
            $appointment->setAttribute('free_cancel_until', $appointment->freeCancelUntilKeptOnAccept());
            // Closed first, so the move does not read it as superseded and release the time being taken.
            $this->states->closeProposal($proposal, 'ACCEPTED', $actor);
            $this->rescheduling->moveOnto($appointment, $hold, $actor, $appointment->id, 'The proposed time is no longer available. Your appointment has not changed.');
        });
        if ($lapsed) {
            throw new InvalidAppointmentTransition('This proposed time is no longer open. Your appointment has not changed.', 'proposal_closed');
        }

        return $appointment;
    }

    public function decline(string $appointmentId, string $proposalId, User $actor): Appointment
    {
        return $this->locked($appointmentId, $proposalId, function (Appointment $appointment) use ($proposalId, $actor) {
            $this->rescheduling->assertPatient($actor, $appointment);
            $proposal = $this->pending($appointment, $proposalId);
            $this->states->closeProposal($proposal, 'DECLINED', $actor);
            $this->notices->rescheduleDeclined($appointment, $this->proposerStillStands($appointment, $proposal) ? $proposal->proposed_by_user_id : null);
        });
    }

    public function withdraw(string $appointmentId, string $proposalId, User $actor): Appointment
    {
        return $this->locked($appointmentId, $proposalId, function (Appointment $appointment) use ($proposalId, $actor) {
            $this->provider($actor, $appointment);
            $this->states->closeProposal($this->pending($appointment, $proposalId), 'WITHDRAWN', $actor);
            $this->notices->rescheduleWithdrawn($appointment);
        });
    }

    /** Marks unanswered proposals EXPIRED and releases their time. Each in its own transaction. Returns how many. */
    public function expireDue(): int
    {
        $done = 0;
        $due = RescheduleProposal::query()->where('status', 'PENDING')->where('expires_at', '<=', CarbonImmutable::now())->orderBy('expires_at')->limit(500)->get();
        foreach ($due as $row) {
            try {
                $this->locked($row->appointment_id, $row->id, function (Appointment $appointment) use ($row, &$done) {
                    $proposal = RescheduleProposal::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
                    if ($proposal->status !== 'PENDING') {
                        return;
                    }
                    $this->states->closeProposal($proposal, 'EXPIRED', null);
                    $this->notices->rescheduleExpired($appointment, $this->proposerStillStands($appointment, $proposal) ? $proposal->proposed_by_user_id : null);
                    $done++;
                });
            } catch (AppointmentBusy) {
                // The next run takes it; an expired proposal can no longer be accepted meanwhile.
            }
        }

        return $done;
    }

    private function provider(User $actor, Appointment $appointment): CancellationParty
    {
        $party = $this->providerParty($actor, $appointment);
        if ($party !== null) {
            return $party;
        }
        // The clinic or doctor whose own visit this is, or that of someone they act for, moves it as the patient (extends review book11 F-3).
        if ($this->access->providerParty($actor, $appointment, 'appointments.reschedule') !== null) {
            abort(403, 'You cannot propose a new time for your own visit, or that of someone you act for.');
        }
        if ($this->access->party($actor, $appointment, 'appointments.reschedule') === CancellationParty::Patient) {
            throw new InvalidAppointmentTransition('Only the clinic or doctor can do this. Move the appointment yourself instead.', 'proposal_provider_only');
        }
        $sees = $this->access->party($actor, $appointment, 'appointments.view') !== null;
        abort($sees ? 403 : 404, $sees ? 'You are not allowed to do this.' : 'Appointment not found.');
    }

    private function pending(Appointment $appointment, string $proposalId): RescheduleProposal
    {
        $proposal = RescheduleProposal::query()->whereKey($proposalId)->where('appointment_id', $appointment->id)->lockForUpdate()->first();
        abort_if($proposal === null, 404, 'Proposal not found.');
        if ($proposal->status !== 'PENDING' || $proposal->expires_at->lte(CarbonImmutable::now())) {
            throw new InvalidAppointmentTransition('This proposed time is no longer open. Your appointment has not changed by this.', 'proposal_closed');
        }

        return $proposal;
    }

    /**
     * Locks the appointment's live holds (and the named proposal's), then the appointment.
     *
     * @param  Closure(Appointment, AppointmentSlotReservation|null): void  $work  the second argument is the named proposal's hold
     */
    private function locked(string $appointmentId, ?string $proposalId, Closure $work): Appointment
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($appointmentId, $proposalId, $work) {
                $holdId = $proposalId === null ? null : DB::table('appointment_reschedule_proposals')->where('id', $proposalId)->where('appointment_id', $appointmentId)->value('reservation_id');
                $holds = AppointmentSlotReservation::query()
                    ->where(fn ($q) => $q->where(fn ($live) => $live->where('appointment_id', $appointmentId)->where('status', 'ACTIVE'))
                        ->when($holdId !== null, fn ($with) => $with->orWhere('id', $holdId)))
                    ->orderBy('id')->lockForUpdate()->get();
                $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->first();
                abort_if($appointment === null, 404, 'Appointment not found.');
                $work($appointment, $holds->firstWhere('id', $holdId));

                return $appointment;
            });
        } catch (QueryException|DeadlockException $e) {
            if ($e instanceof DeadlockException || in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new AppointmentBusy;
            }
            if (in_array($e->getCode(), ['23505', '23P01'], true)) {
                throw new SlotUnavailable;
            }
            throw $e;
        }
    }
}
