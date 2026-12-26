<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\CancellationFacts;
use App\Modules\Appointments\DTOs\ClinicVisit;
use App\Modules\Appointments\DTOs\ClinicVisitRow;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\PaidOutcome;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Models\AppointmentStatusHistory;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use LogicException;

final class PayableAppointmentsService implements PayableAppointments
{
    public function __construct(
        private readonly AppointmentStateMachine $states,
        private readonly AppointmentAccess $access,
        private readonly AppointmentNotices $notices,
        private readonly BookableSlots $slots,
        private readonly ClinicAccess $clinics,
        private readonly CoverageChecks $coverage,
    ) {}

    public function lock(string $appointmentId): ?PayableAppointment
    {
        $hold = $this->lockHold($appointmentId);
        $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->first();

        return $appointment === null ? null : $this->payable($appointment, $hold);
    }

    public function find(string $appointmentId): ?PayableAppointment
    {
        $appointment = Appointment::query()->find($appointmentId);
        $hold = AppointmentSlotReservation::query()->where('appointment_id', $appointmentId)->where('status', 'ACTIVE')->first();

        return $appointment === null ? null : $this->payable($appointment, $hold);
    }

    public function clinicVisit(string $appointmentId): ?ClinicVisit
    {
        $appointment = Appointment::query()->find($appointmentId);
        if ($appointment === null) {
            return null;
        }
        $coverage = $appointment->payer_type === 'HMO' ? $this->coverage->summary($appointmentId) : null;
        $completed = $appointment->status !== AppointmentStatus::Completed->value ? null
            : AppointmentStatusHistory::query()->where('appointment_id', $appointmentId)->where('to_status', AppointmentStatus::Completed->value)->value('occurred_at');
        $location = $appointment->clinic_location_id;

        return new ClinicVisit(
            $location === null ? null : ClinicLocation::query()->whereKey($location)->value('clinic_id'),
            $location,
            in_array($coverage['status'] ?? null, ['REJECTED', 'UNAVAILABLE'], true),
            $coverage['self_pay_consented'] ?? false,
            $completed === null ? null : CarbonImmutable::parse($completed),
            (string) $appointment->getAttribute('booked_by_user_id'),
            $this->deskDue($appointment),
        );
    }

    /** The accepted total less what was to be paid online; all of it where staff waived the reservation fee (booking fees increment 13). */
    private function deskDue(Appointment $appointment): ?int
    {
        if ($appointment->payer_type !== 'SELF_PAY' || ! $this->slots->bookingSettingsEnabled()) {
            return null;
        }
        $terms = DB::table('appointment_terms')->leftJoin('reservation_fee_waivers as w', fn (JoinClause $join) => $join
            ->on('w.appointment_id', '=', 'appointment_terms.appointment_id')->where('w.source', 'STAFF'))
            ->where('appointment_terms.appointment_id', $appointment->id)->first(['total_due', 'online_due', 'w.source']);

        return $terms === null ? null : (int) $terms->total_due - ($terms->source === null ? (int) $terms->online_due : 0);
    }

    public function visitRows(array $appointmentIds): array
    {
        $rows = [];
        foreach (Appointment::query()->whereIn('id', $appointmentIds)->get() as $appointment) {
            $rows[$appointment->id] = $this->visitRow($appointment);
        }

        return $rows;
    }

    public function unrecordedClinicVisits(Builder $recordedIds, ?array $locationIds, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator
    {
        $completed = AppointmentStatus::Completed->value;
        $rows = Appointment::query()->toBase()
            ->joinSub($this->coverage->failedAppointmentChecks(), 'f', 'f.appointment_id', '=', 'appointments.id')
            ->where('appointments.payer_type', 'HMO')->whereNotNull('appointments.clinic_location_id')->where('appointments.fee_amount', '>', 0)
            ->whereNotIn('appointments.id', $recordedIds)
            ->where(fn (Builder $q) => $q->where('appointments.status', $completed)->orWhere(fn (Builder $open) => $open
                ->whereIn('appointments.status', [AppointmentStatus::Confirmed->value, AppointmentStatus::CheckedIn->value, AppointmentStatus::InProgress->value])
                ->whereRaw('f.consented')->where('appointments.ends_at', '<=', CarbonImmutable::now())))
            ->when($locationIds !== null, fn (Builder $q) => $q->whereIn('appointments.clinic_location_id', $locationIds ?? []))
            ->when($clinicId !== null, fn (Builder $q) => $q->whereIn('appointments.clinic_location_id', ClinicLocation::query()->withoutGlobalScopes()->where('clinic_id', $clinicId)->select('id')->toBase()))
            ->when($start !== null, fn (Builder $q) => $q->where('appointments.starts_at', '>=', $start))
            ->when($end !== null, fn (Builder $q) => $q->where('appointments.starts_at', '<', $end))
            ->select('appointments.id')
            ->selectRaw("CASE WHEN appointments.status <> ? THEN 'NOT_COMPLETED' WHEN f.consented THEN 'NOT_RECORDED' ELSE 'NO_CONSENT' END AS missing_group", [$completed])
            ->orderBy('appointments.starts_at')->orderBy('appointments.id')
            ->paginate($perPage, ['*'], 'page', $page);

        $appointments = Appointment::query()->whereIn('id', array_map(fn (\stdClass $r) => $r->id, $rows->items()))->get()->keyBy('id');

        return new LengthAwarePaginator(
            array_map(fn (\stdClass $r) => $this->visitRow($appointments->get($r->id) ?? throw new LogicException('A listed visit exists.'), $r->missing_group), $rows->items()),
            $rows->total(), $perPage, $page,
        );
    }

    public function unpaidDeskVisits(Builder $collected, ?array $locationIds, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator
    {
        $due = 'appointment_terms.total_due - CASE WHEN w.appointment_id IS NULL THEN appointment_terms.online_due ELSE 0 END';
        $rows = Appointment::query()->toBase()
            ->join('appointment_terms', 'appointment_terms.appointment_id', '=', 'appointments.id')
            ->leftJoin('reservation_fee_waivers as w', fn (JoinClause $join) => $join->on('w.appointment_id', '=', 'appointments.id')->where('w.source', 'STAFF'))
            ->leftJoinSub($collected, 'c', 'c.appointment_id', '=', 'appointments.id')
            ->where('appointments.status', AppointmentStatus::Completed->value)->where('appointments.payer_type', 'SELF_PAY')->whereNotNull('appointments.clinic_location_id')
            ->whereRaw("{$due} > COALESCE(c.collected, 0) + COALESCE(c.discounted, 0)")
            ->when(! $this->slots->bookingSettingsEnabled(), fn (Builder $q) => $q->whereRaw('false'))
            ->when($locationIds !== null, fn (Builder $q) => $q->whereIn('appointments.clinic_location_id', $locationIds ?? []))
            ->when($clinicId !== null, fn (Builder $q) => $q->whereIn('appointments.clinic_location_id', ClinicLocation::query()->withoutGlobalScopes()->where('clinic_id', $clinicId)->select('id')->toBase()))
            ->when($start !== null, fn (Builder $q) => $q->where('appointments.starts_at', '>=', $start))
            ->when($end !== null, fn (Builder $q) => $q->where('appointments.starts_at', '<', $end))
            ->select('appointments.id')->selectRaw("{$due} AS desk_due, COALESCE(c.collected, 0) AS desk_collected, COALESCE(c.discounted, 0) AS desk_discounted")
            ->orderBy('appointments.starts_at')->orderBy('appointments.id')->paginate($perPage, ['*'], 'page', $page);
        $appointments = Appointment::query()->whereIn('id', array_column($rows->items(), 'id'))->get()->keyBy('id');

        return new LengthAwarePaginator(array_map(
            fn (\stdClass $r) => $this->visitRow($appointments->get($r->id) ?? abort(404), deskDue: (int) $r->desk_due, deskCollected: (int) $r->desk_collected, deskDiscounted: (int) $r->desk_discounted), $rows->items()),
            $rows->total(), $perPage, $page);
    }

    private function visitRow(Appointment $appointment, ?string $missingGroup = null, ?int $deskDue = null, ?int $deskCollected = null, ?int $deskDiscounted = null): ClinicVisitRow
    {
        return new ClinicVisitRow(
            $appointment->id, (string) $appointment->getAttribute('reference_code'), $appointment->clinic_location_id, $appointment->doctor_profile_id,
            $appointment->starts_at, (string) $appointment->getAttribute('timezone'), (int) $appointment->getAttribute('fee_amount'),
            (string) $appointment->getAttribute('currency'), $missingGroup, $deskDue, $deskCollected, $deskDiscounted,
        );
    }

    public function knows(User $user, string $appointmentId): bool
    {
        $appointment = Appointment::query()->find($appointmentId);

        return $appointment !== null && ($this->access->party($user, $appointment, 'appointments.view') !== null
            || ($appointment->clinic_location_id !== null && $this->clinics->isMemberAtLocation($user, $appointment->clinic_location_id)));
    }

    public function extendHoldForPayment(string $appointmentId): ?CarbonImmutable
    {
        $hold = $this->lockHold($appointmentId);
        $appointment = Appointment::query()->find($appointmentId);
        // Only a booking awaiting payment: a CONFIRMED one's live hold is a proposed new time (D-22b).
        if ($hold === null || $appointment === null || $appointment->status !== AppointmentStatus::PendingPayment->value) {
            return null;
        }
        /** @var CarbonImmutable $expires */
        $expires = $hold->getAttribute('expires_at');
        if ($expires->lte(CarbonImmutable::now())) {
            return null;
        }
        if ((int) $hold->getAttribute('extended_count') === 0) {
            $expires = $expires->addMinutes($this->slots->holdExtensionMinutes(
                $appointment->doctor_profile_id, $appointment->clinic_location_id, (string) $appointment->getAttribute('doctor_service_mode_id')));
            $hold->forceFill(['expires_at' => $expires, 'extended_count' => 1])->save();
        }

        return $expires;
    }

    public function confirmPaid(string $appointmentId): PaidOutcome
    {
        $this->lockHold($appointmentId);
        $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->firstOrFail();

        return match (AppointmentStatus::from($appointment->status)) {
            AppointmentStatus::PendingPayment => $this->confirmPending($appointment),
            AppointmentStatus::Expired => $this->reclaim($appointment),
            // A booking the patient or clinic cancelled is never brought back.
            AppointmentStatus::Cancelled => PaidOutcome::BookingCancelled,
            default => PaidOutcome::AlreadyConfirmed,
        };
    }

    public function approvalTimeGone(string $appointmentId): bool
    {
        $appointment = Appointment::query()->find($appointmentId);

        return $appointment !== null && $appointment->status === AppointmentStatus::PendingPayment->value
            && $this->clinicApproves($appointment) && $this->answerBy($appointment) === null;
    }

    public function status(string $appointmentId): ?AppointmentStatus
    {
        $status = Appointment::query()->whereKey($appointmentId)->value('status');

        return is_string($status) ? AppointmentStatus::from($status) : null;
    }

    public function standing(User $user, string $appointmentId, string $permission): ?string
    {
        $appointment = Appointment::query()->find($appointmentId);
        if ($appointment === null) {
            return null;
        }
        if ($user->can($permission) && $this->access->mayActForPatient($user, $appointment->patient_profile_id)) {
            return 'PAYER';
        }

        return $this->access->party($user, $appointment, 'appointments.view') !== null ? 'OTHER' : null;
    }

    public function payerAppointmentIds(User $user): Builder
    {
        return DB::table('appointments')->select('id')->whereIn('patient_profile_id', $this->access->patientProfileIds($user));
    }

    public function patientUserIds(string $appointmentId): array
    {
        $profile = Appointment::query()->whereKey($appointmentId)->value('patient_profile_id');

        return is_string($profile) ? $this->access->patientUserIds($profile) : [];
    }

    public function isProvider(User $user, string $appointmentId): bool
    {
        $appointment = Appointment::query()->find($appointmentId);
        if ($appointment === null) {
            return false;
        }

        // The relationship, not a grant: a member whose clinic role was revoked is still conflicted.
        return DoctorProfile::query()->whereKey($appointment->doctor_profile_id)->where('user_id', $user->id)->exists()
            || ($appointment->clinic_location_id !== null && $this->clinics->isMemberAtLocation($user, $appointment->clinic_location_id));
    }

    public function bookedBy(string $appointmentId): ?string
    {
        $id = Appointment::query()->whereKey($appointmentId)->value('booked_by_user_id');

        return is_string($id) ? $id : null;
    }

    public function involving(User $user, array $appointmentIds): array
    {
        $appointments = Appointment::query()->whereIn('id', $appointmentIds)->get(['id', 'patient_profile_id', 'doctor_profile_id', 'clinic_location_id', 'booked_by_user_id']);
        if ($appointments->isEmpty()) {
            return [];
        }
        $patients = array_flip($this->access->patientProfileIds($user));
        $doctors = DoctorProfile::query()->where('user_id', $user->id)->pluck('id')->flip();
        $locations = array_flip($this->clinics->memberLocationsAmong($user, array_values(array_filter($appointments->pluck('clinic_location_id')->unique()->all()))));

        return array_values($appointments->filter(fn (Appointment $a) => isset($patients[$a->patient_profile_id]) || $doctors->has($a->doctor_profile_id)
            || $a->getAttribute('booked_by_user_id') === $user->id
            || ($a->clinic_location_id !== null && isset($locations[$a->clinic_location_id])))->map(fn (Appointment $a) => $a->id)->all());
    }

    public function cancellationFacts(array $appointmentIds): array
    {
        $cancelledAt = AppointmentStatusHistory::query()->whereIn('appointment_id', $appointmentIds)
            ->where('to_status', AppointmentStatus::Cancelled->value)->pluck('occurred_at', 'appointment_id');
        $facts = [];
        // Under accepted terms a clinic or doctor cancel returns everything (the owner's rule).
        $termed = DB::table('appointment_terms')->whereIn('appointment_id', $appointmentIds)->pluck('appointment_id')->flip();
        foreach (Appointment::query()->whereIn('id', $appointmentIds)->where('status', AppointmentStatus::Cancelled->value)->get() as $appointment) {
            $at = $cancelledAt->get($appointment->id);
            $facts[$appointment->id] = new CancellationFacts(
                CancellationParty::tryFrom((string) $appointment->getAttribute('cancelled_by_party')),
                // The column is text: only a known code goes out.
                CancellationReason::tryFrom((string) $appointment->getAttribute('cancellation_reason')),
                $at === null ? null : CarbonImmutable::parse($at),
                $appointment->starts_at,
                (string) $appointment->getAttribute('timezone'),
                RefundEligibility::tryFrom((string) $appointment->getAttribute('refund_eligibility')),
                // The same rule RefundEligibility used at cancel time: snapshot first, config default second.
                $termed->has($appointment->id) ? 100 : (int) (($appointment->policy_snapshot ?? [])['doctor_cancel_refund_percent'] ?? config('appointments.policy_defaults.doctor_cancel_refund_percent')),
            );
        }

        return $facts;
    }

    public function feeWaivers(array $appointmentIds): array
    {
        $waivers = [];
        foreach (DB::table('reservation_fee_waivers')->whereIn('appointment_id', $appointmentIds)->get(['appointment_id', 'source', 'reason_code', 'amount_waived']) as $row) {
            $waivers[(string) $row->appointment_id] = ['source' => (string) $row->source, 'reason_code' => (string) $row->reason_code, 'amount_waived' => (int) $row->amount_waived];
        }

        return $waivers;
    }

    private function payable(Appointment $appointment, ?AppointmentSlotReservation $hold): PayableAppointment
    {
        return new PayableAppointment($appointment->id, $appointment->doctor_profile_id, AppointmentStatus::from($appointment->status),
            $appointment->fee_amount, $appointment->currency, $hold?->getAttribute('expires_at'),
            $appointment->clinic_location_id === null ? null : ClinicLocation::query()->whereKey($appointment->clinic_location_id)->value('clinic_id'),
            $appointment->getAttribute('doctor_service_id'), $this->onlineDue($appointment));
    }

    /** What the gateway is asked for: the online part of the accepted terms; the whole fee for a booking made without them. */
    private function onlineDue(Appointment $appointment): int
    {
        return (int) (DB::table('appointment_terms')->where('appointment_id', $appointment->id)->where('online_due', '>', 0)->value('online_due') ?? $appointment->fee_amount);
    }

    public function paymentFacts(string $appointmentId): array
    {
        $row = DB::table('appointments as a')->leftJoin('appointment_terms as t', 't.appointment_id', '=', 'a.id')
            ->leftJoin('reservation_fee_waivers as w', fn (JoinClause $join) => $join->on('w.appointment_id', '=', 'a.id')->where('w.source', 'STAFF'))
            ->where('a.id', $appointmentId)->select(['a.status', 'a.confirm_by', 't.payment_choice', 't.total_due', 't.online_due', 'w.source'])
            ->selectRaw('EXISTS (SELECT 1 FROM appointment_status_history h WHERE h.appointment_id = a.id AND h.reason = ?) AS paid_too_late', [Appointment::PAID_TOO_LATE])
            ->first();
        if ($row === null) {
            return ['status' => '', 'due_at_clinic' => null, 'expiry_reason' => null];
        }
        $status = AppointmentStatus::from((string) $row->status);
        $online = $row->source === null && in_array($row->payment_choice, [PaymentChoice::ReservationFee->value, PaymentChoice::FullOnline->value], true);

        return [
            'status' => $status->value,
            'due_at_clinic' => ! $online ? null : ($status->isOff() ? 0 : (int) $row->total_due - (int) $row->online_due),
            'expiry_reason' => Appointment::expiryReason($status, $row->confirm_by !== null, (bool) $row->paid_too_late),
        ];
    }

    private function lockHold(string $appointmentId): ?AppointmentSlotReservation
    {
        return AppointmentSlotReservation::query()->where('appointment_id', $appointmentId)->orderBy('id')->lockForUpdate()->get()
            ->firstWhere('status', 'ACTIVE');
    }

    /** The booking still has its time (a hold past expiry that nobody swept is still ours: taking the time would have expired it). */
    private function confirmPending(Appointment $appointment): PaidOutcome
    {
        if ($appointment->starts_at->lte(CarbonImmutable::now())) {
            return PaidOutcome::SlotLost;
        }
        $approves = $this->clinicApproves($appointment);
        $confirmBy = $approves ? $this->answerBy($appointment) : null;
        if ($approves && $confirmBy === null) {
            // Too late for the clinic's open hour (HAG-169): the booking ends now and the money goes back. Never confirmed without the clinic.
            $this->states->apply($appointment, AppointmentStatus::Expired, null, 'SYSTEM', Appointment::PAID_TOO_LATE);
            $held = AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE');
            $slotIds = (clone $held)->pluck('doctor_availability_slot_id')->filter()->values()->all();
            $held->update(['status' => 'RELEASED', 'updated_at' => now()]);
            $this->slots->release(array_values($slotIds));

            return PaidOutcome::SlotLost;
        }
        if ($approves) {
            $this->states->apply($appointment, AppointmentStatus::PendingConfirmation, null, 'SYSTEM', 'PAYMENT_RECEIVED', ['confirm_by' => $confirmBy]);
        } else {
            $this->states->apply($appointment, AppointmentStatus::Confirmed, null, 'SYSTEM', 'PAYMENT_CONFIRMED');
        }
        AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE')->update(['status' => 'CONVERTED', 'updated_at' => now()]);
        $slotId = $appointment->getAttribute('doctor_availability_slot_id');
        if (is_string($slotId)) {
            $this->slots->markBooked($slotId);
        }

        return $this->paid($appointment);
    }

    /** D-10: the hold was lost. Take the booking back only if the same time is still offered and free. */
    private function reclaim(Appointment $appointment): PaidOutcome
    {
        // One that waited for the clinic and was not answered stays ended.
        if ($appointment->confirm_by !== null) {
            return PaidOutcome::SlotLost;
        }
        $approves = $this->clinicApproves($appointment);
        $confirmBy = $approves ? $this->answerBy($appointment) : null;
        if ($approves && $confirmBy === null) {
            return PaidOutcome::SlotLost;
        }
        $slotId = $this->slots->reclaim($appointment->doctor_profile_id, (string) $appointment->getAttribute('doctor_service_mode_id'), $appointment->starts_at, $appointment->ends_at);
        if ($slotId === null) {
            return PaidOutcome::SlotLost;
        }
        try {
            // Savepoint: appointments_doctor_no_overlap has the last word.
            DB::transaction(fn () => $this->states->reviveAfterLatePayment($appointment, $slotId, $confirmBy));
        } catch (QueryException $e) {
            if ($e->getCode() !== '23P01') {
                throw $e;
            }

            return PaidOutcome::SlotLost;
        }
        $this->slots->markBooked($slotId);

        return $this->paid($appointment);
    }

    /** Tells those concerned what the payment did, and says so to the caller. */
    private function paid(Appointment $appointment): PaidOutcome
    {
        if ($appointment->status === AppointmentStatus::PendingConfirmation->value) {
            $this->notices->paidAwaitingApproval($appointment);

            return PaidOutcome::AwaitingApproval;
        }
        $this->notices->confirmed($appointment);

        return PaidOutcome::Confirmed;
    }

    /** What the patient accepted when booking, not what the clinic does now. */
    private function clinicApproves(Appointment $appointment): bool
    {
        return DB::table('appointment_terms')->where('appointment_id', $appointment->id)->where('approval_mode', 'MANUAL')->exists();
    }

    /** The clinic's time to answer, from now: it can only answer a paid booking once the money is here. */
    private function answerBy(Appointment $appointment): ?CarbonImmutable
    {
        $rule = fn (string $field) => (int) (($appointment->policy_snapshot ?? [])[$field] ?? 0);

        return $this->slots->answerDeadline($appointment->doctor_profile_id, $appointment->clinic_location_id, CarbonImmutable::now(), $appointment->starts_at,
            $rule('confirmation_hold_hours'), $rule('min_booking_notice_minutes'));
    }
}
