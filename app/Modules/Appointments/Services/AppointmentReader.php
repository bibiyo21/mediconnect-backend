<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\AppointmentPaymentOffer;
use App\Modules\Appointments\Contracts\ClinicPayments;
use App\Modules\Appointments\Contracts\OnlinePayments;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Models\AppointmentStatusHistory;
use App\Modules\Appointments\Models\RescheduleProposal;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Consultations\Contracts\AppointmentConsultations;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Doctors\Models\DoctorService;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** Reads are scoped in the query itself, so rows the caller has no standing for are never loaded (rbac-permissions.md §1). */
final class AppointmentReader
{
    private const PAGE = 20;

    public function __construct(
        private readonly AppointmentAccess $access,
        private readonly AppointmentPaymentOffer $payments,
        private readonly RescheduleProposals $proposals,
        private readonly ClinicAccess $clinics,
        private readonly AppointmentActions $cancellations,
        private readonly CoverageChecks $coverage,
        private readonly ClinicPayments $clinicPayments,
        private readonly AppointmentConsultations $consultations,
        private readonly OnlinePayments $onlinePayments,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Appointment>
     */
    public function list(User $user, array $filters): CursorPaginator
    {
        $query = Appointment::query();
        match ($filters['as'] ?? 'patient') {
            'doctor' => $this->forDoctor($query, $user),
            'clinic' => $this->forClinic($query, $user, (string) $filters['clinic_id']),
            default => $query->whereIn('patient_profile_id', $this->access->patientProfileIds($user)),
        };
        $direction = ($filters['order'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        return $query
            ->when(isset($filters['clinic_location_id']), fn (Builder $q) => $q->where('clinic_location_id', $filters['clinic_location_id']))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(isset($filters['from']), fn (Builder $q) => $q->where('starts_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $q) => $q->where('starts_at', '<', $filters['to']))
            ->orderBy('starts_at', $direction)->orderBy('id', $direction)
            ->cursorPaginate(self::PAGE);
    }

    /** The appointment and the caller's capacity; 404 without any standing. */
    public function find(User $user, string $appointmentId): Appointment
    {
        $appointment = Appointment::query()->find($appointmentId);
        abort_if($appointment === null || $this->access->party($user, $appointment, 'appointments.view') === null, 404, 'Appointment not found.');

        return $appointment;
    }

    /**
     * What each row needs to be shown, in one query per kind. Names only: no contact details, dates of birth or clinical fields.
     *
     * @param  list<Appointment>  $appointments
     * @return list<array<string, mixed>>
     */
    public function present(User $user, array $appointments): array
    {
        $ids = fn (string $column) => array_values(array_unique(array_filter(array_map(fn (Appointment $a) => $a->getAttribute($column), $appointments))));
        $patients = PatientProfile::query()->withTrashed()->whereIn('id', $ids('patient_profile_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $doctors = DoctorProfile::query()->whereIn('id', $ids('doctor_profile_id'))->get(['id', 'display_name'])->keyBy('id');
        $locations = ClinicLocation::query()->with('clinic')->whereIn('id', $ids('clinic_location_id'))->get()->keyBy('id');
        $services = DoctorService::query()->whereIn('id', $ids('doctor_service_id'))->get(['id', 'name'])->keyBy('id');
        $holds = AppointmentSlotReservation::query()->whereIn('appointment_id', array_map(fn (Appointment $a) => $a->id, $appointments))->where('status', 'ACTIVE')
            // hold_expires_at is about payment; a proposed new time's hold is not that.
            ->whereNotIn('id', DB::table('appointment_reschedule_proposals')->select('reservation_id'))->get()->keyBy('appointment_id');

        $proposed = RescheduleProposal::query()->open()->whereIn('appointment_id', array_map(fn (Appointment $a) => $a->id, $appointments))->pluck('appointment_id')->flip();

        $seesPayment = $this->paymentViewer($user);
        $money = $this->clinicMoney($appointments);

        return array_map(fn (Appointment $a) => [
            'appointment' => $a,
            'sees_payment' => $seesPayment($a),
            'due_at_clinic' => $money[$a->id]['due_at_clinic'] ?? null,
            'paid_at_clinic' => $money[$a->id]['paid_at_clinic'] ?? null,
            'discounted_at_clinic' => $money[$a->id]['discounted_at_clinic'] ?? null,
            'paid_online' => $money[$a->id]['paid_online'] ?? null,
            'due_online' => $money[$a->id]['due_online'] ?? null,
            'fee_waived_by_clinic' => $money[$a->id]['fee_waived_by_clinic'] ?? false,
            'approval_mode' => $money[$a->id]['approval_mode'] ?? null,
            'expiry_reason' => Appointment::expiryReason(AppointmentStatus::from($a->status), $a->confirm_by !== null, $money[$a->id]['paid_too_late'] ?? false),
            'patient' => $patients->get($a->patient_profile_id),
            'doctor' => $doctors->get($a->doctor_profile_id),
            'location' => $a->clinic_location_id === null ? null : $locations->get($a->clinic_location_id),
            'service' => $services->get($a->getAttribute('doctor_service_id')),
            'hold' => $holds->get($a->id),
            'has_open_reschedule_proposal' => $proposed->has($a->id),
        ], $appointments);
    }

    /**
     * What the accepted terms say of each booking that has them, by appointment id: how it is approved and, for a priced self-pay
     * visit, the money lines in centavos. One query for the page. `due_at_clinic` is what is still to be collected there: nothing once
     * the visit will not take place, less what the clinic has recorded once it is completed. Only a booking that pays online, the
     * reservation fee or everything, has `paid_online` and `due_online`. Payments is asked at most once for each of the two, for the
     * bookings of the page that pay online and for the completed ones with money due at the clinic.
     *
     * @param  list<Appointment>  $appointments
     * @return array<string, array{approval_mode: string, due_at_clinic?: int, paid_at_clinic?: int|null, discounted_at_clinic?: int|null, paid_online?: int|null, due_online?: int|null, fee_waived_by_clinic?: bool, paid_too_late?: bool}>
     */
    private function clinicMoney(array $appointments): array
    {
        if ($appointments === []) {
            return [];
        }
        $all = $priced = [];
        foreach ($appointments as $a) {
            $all[$a->id] = $a;
            if ($a->payer_type === 'SELF_PAY' && $a->fee_amount > 0) {
                $priced[$a->id] = $a;
            }
        }
        $rows = DB::table('appointment_terms')->whereIn('appointment_terms.appointment_id', array_keys($all))
            ->leftJoin('reservation_fee_waivers', fn (JoinClause $join) => $join->on('reservation_fee_waivers.appointment_id', '=', 'appointment_terms.appointment_id')
                ->where('source', 'STAFF'))
            ->select(['appointment_terms.appointment_id', 'approval_mode', 'payment_choice', 'total_due', 'online_due', 'source'])
            // Only a clinic that approves by hand can be paid too late, so only its bookings look at their history.
            ->selectRaw('approval_mode = ? AND EXISTS (SELECT 1 FROM appointment_status_history h WHERE h.appointment_id = appointment_terms.appointment_id AND h.reason = ?) AS paid_too_late', ['MANUAL', Appointment::PAID_TOO_LATE])
            ->get();
        $terms = $rows->filter(fn (\stdClass $row) => $row->payment_choice !== null && isset($priced[$row->appointment_id]));
        // A staff waiver makes it a booking to be paid at the clinic: nothing online, whatever was accepted (increment 12).
        foreach ($terms as $row) {
            if ($row->source !== null) {
                [$row->payment_choice, $row->online_due] = [PaymentChoice::Clinic->value, 0];
            }
        }
        $payOnline = array_values($terms->where('payment_choice', '!=', PaymentChoice::Clinic->value)->map(fn (\stdClass $row) => (string) $row->appointment_id)->all());
        $held = $payOnline === [] ? [] : $this->onlinePayments->held($payOnline);
        // A desk payment is recorded only after completion, so only those are asked about.
        $atDesk = $this->clinicPayments->desk(array_values($terms->filter(fn (\stdClass $row) => $priced[$row->appointment_id]->status === AppointmentStatus::Completed->value
            && $row->total_due > $row->online_due)->map(fn (\stdClass $row) => (string) $row->appointment_id)->all()));

        $money = [];
        foreach ($rows as $row) {
            $money[(string) $row->appointment_id] = ['approval_mode' => (string) $row->approval_mode];
        }
        foreach ($terms as $row) {
            $id = (string) $row->appointment_id;
            $status = AppointmentStatus::from($priced[$id]->status);
            $online = $row->payment_choice !== PaymentChoice::Clinic->value;
            $money[$id] += [
                'due_at_clinic' => $status->isOff() ? 0 : max(0, (int) $row->total_due - (int) $row->online_due - array_sum($atDesk[$id] ?? [])),
                'paid_at_clinic' => $atDesk[$id]['collected'] ?? null,
                'discounted_at_clinic' => $atDesk[$id]['discounted'] ?? null,
                'paid_online' => $online ? ($held[$id] ?? 0) : null,
                'due_online' => $online ? ($status === AppointmentStatus::PendingPayment ? (int) $row->online_due : 0) : null,
                'fee_waived_by_clinic' => $row->source !== null,
                'paid_too_late' => (bool) $row->paid_too_late,
            ];
        }

        return $money;
    }

    /**
     * Who gets the payment fields (`payments.view`, rbac-permissions.md §5): the patient or guardian, the appointment's doctor, or a clinic
     * member at its location. Lookups are shared across a page.
     *
     * @return Closure(Appointment): bool
     */
    private function paymentViewer(User $user): Closure
    {
        $own = $user->can('payments.view') ? $this->access->patientProfileIds($user) : [];
        $doctorId = $this->access->doctorId($user, 'payments.view');
        $locations = [];

        return function (Appointment $a) use ($user, $own, $doctorId, &$locations): bool {
            if (in_array($a->patient_profile_id, $own, true) || $a->doctor_profile_id === $doctorId) {
                return true;
            }
            $location = $a->clinic_location_id;

            return $location !== null && ($locations[$location] ??= $this->clinics->memberAllowsAtLocation($user, 'payments.view', $location));
        };
    }

    /**
     * One appointment with its history and the actions open to this caller.
     *
     * @param  bool  $withCancellationPreview  the single read only; the preview is null unless this caller, as the patient or guardian, may cancel
     * @return array<string, mixed>
     */
    public function detail(User $user, Appointment $appointment, bool $withCancellationPreview = false): array
    {
        $proposal = RescheduleProposal::openFor($appointment->id);

        $blocked = $this->payments->blockedReason($user, $appointment->id);
        $actions = $this->allowedActions($user, $appointment, $proposal, $blocked === null);
        $preview = $withCancellationPreview ? ['cancellation_preview' => in_array('cancel', $actions, true)
            && $this->access->party($user, $appointment, 'appointments.cancel') === CancellationParty::Patient
                ? $this->cancellations->cancellationPreview($appointment) : null] : [];

        $row = $this->present($user, [$appointment])[0];

        return [
            ...$preview,
            ...$row,
            // One read decides both, so the flag cannot disagree with the proposal if it expires in between.
            'has_open_reschedule_proposal' => $proposal !== null,
            'reschedule_proposal' => $proposal === null ? null : $this->presentProposal($appointment, $proposal, (bool) $row['sees_payment']),
            'history' => array_values(AppointmentStatusHistory::query()->where('appointment_id', $appointment->id)->orderBy('id')->get()->all()),
            'allowed_actions' => $actions,
            'pay_blocked_reason' => $appointment->status === AppointmentStatus::PendingPayment->value ? $blocked : null,
            'coverage' => $this->coverage->summary($appointment->id),
            ...$this->deskRecords($user, $appointment),
            ...$this->discountRecord($user, $appointment, $row['discounted_at_clinic'] !== null),
        ];
    }

    /**
     * The lawful discount with its kind, for the patient's side and the clinic only: which discount it is says something about the patient.
     *
     * @return array{lawful_discount?: array{id: string, kind: string, amount: int, currency: string, recorded_at: string}}
     */
    private function discountRecord(User $user, Appointment $appointment, bool $discounted): array
    {
        $record = $discounted && ($this->access->mayActForPatient($user, $appointment->patient_profile_id)
            || $this->access->providerParty($user, $appointment, 'appointments.view') === CancellationParty::Clinic)
            ? $this->clinicPayments->lawfulDiscount($appointment->id) : null;

        return $record === null ? [] : ['lawful_discount' => $record];
    }

    /**
     * `clinic_payment` in all, and for a self-pay visit each part-payment; the clinic's slip numbers go to the clinic only.
     *
     * @return array{clinic_payment: array{amount_collected: int, currency: string, recorded_at: string}|null, desk_payments: list<array{id: string, amount_collected: int, currency: string, method: string|null, reference?: string|null, recorded_at: string}>|null}
     */
    private function deskRecords(User $user, Appointment $appointment): array
    {
        $records = $this->clinicPayments->recorded($appointment->id);
        if ($records === null) {
            return ['clinic_payment' => null, 'desk_payments' => null];
        }
        ['entries' => $entries] = $records;
        unset($records['entries']);
        if ($appointment->payer_type !== 'SELF_PAY') {
            return ['clinic_payment' => $records, 'desk_payments' => null];
        }
        $clinic = $this->access->providerParty($user, $appointment, 'appointments.view') === CancellationParty::Clinic;

        return ['clinic_payment' => $records, 'desk_payments' => array_map(fn (array $e) => ['id' => $e['id'], 'amount_collected' => $e['amount_collected'],
            'currency' => $records['currency'], 'method' => $e['method'], ...($clinic ? ['reference' => $e['reference']] : []), 'recorded_at' => $e['recorded_at']], $entries)];
    }

    /** @return array{id: string, proposed_by: string, starts_at: string, ends_at: string, expires_at: string, free_cancel_until_if_accepted: string|null, kept_if_accepted?: array{amount: int, currency: string}} */
    private function presentProposal(Appointment $appointment, RescheduleProposal $proposal, bool $seesPayment): array
    {
        $hold = AppointmentSlotReservation::query()->findOrFail($proposal->reservation_id);
        /** @var CarbonImmutable $starts */
        $starts = $hold->getAttribute('starts_at');
        /** @var CarbonImmutable $ends */
        $ends = $hold->getAttribute('ends_at');
        $after = clone $appointment;
        $after->setAttribute('free_cancel_until', $appointment->freeCancelUntilKeptOnAccept());
        $terms = $appointment->refundTerms();
        $kept = $terms === null ? null : BookingTermsCalculator::keptOnLateCancel($terms['reservation_fee'], $terms['rule']);

        return [
            'id' => $proposal->id,
            'proposed_by' => $proposal->proposed_by_party,
            'starts_at' => $starts->utc()->toIso8601ZuluString(),
            'ends_at' => $ends->utc()->toIso8601ZuluString(),
            'expires_at' => $proposal->expires_at->utc()->toIso8601ZuluString(),
            'free_cancel_until_if_accepted' => match (true) {
                $appointment->fee_amount === 0 || $appointment->payer_type === 'HMO' || $appointment->paysAtClinic() => null,
                // Nothing is ever kept: free until the new start (review book10 R-1).
                $kept === 0 => $starts->utc()->toIso8601ZuluString(),
                ($terms['rule'] ?? null) === 'NON_REFUNDABLE' => null,
                default => $after->freeCancelUntil($starts)->utc()->toIso8601ZuluString(),
            },
            // What a late cancel would keep after accepting, of the money paid online (review book10 R-2).
            // Sent only where there is an amount to say.
            ...($terms === null || ! $seesPayment || $appointment->payer_type === 'HMO' || $appointment->paysAtClinic()
                ? [] : ['kept_if_accepted' => ['amount' => min((int) $kept, $terms['online_due']), 'currency' => $appointment->currency]]),
        ];
    }

    /** @return list<string> */
    private function allowedActions(User $user, Appointment $appointment, ?RescheduleProposal $proposal, bool $mayPay): array
    {
        $from = AppointmentStatus::from($appointment->status);
        $actions = $mayPay ? ['pay'] : [];
        // isOwnVisit reads the database: asked once, and only where an action depends on it (review book12 N-1).
        $own = null;
        $ownVisit = function () use (&$own, $user, $appointment): bool {
            return $own ??= $this->access->isOwnVisit($user, $appointment);
        };
        $party = $this->access->party($user, $appointment, 'appointments.cancel');
        if ($party !== null && AppointmentStateMachine::allows($from, AppointmentStatus::Cancelled)
            && ($party === CancellationParty::Patient ? AppointmentStateMachine::patientMayCancel($appointment) : ! $ownVisit())) {
            $actions[] = 'cancel';
        }
        if ($this->access->party($user, $appointment, 'appointments.reschedule') === CancellationParty::Patient && AppointmentRescheduling::refusal($appointment) === null) {
            $actions[] = 'reschedule';
        }
        if ($proposal !== null && $this->access->party($user, $appointment, 'appointments.reschedule') === CancellationParty::Patient) {
            if ($this->proposals->proposerStillStands($appointment, $proposal)) {
                $actions[] = 'accept_reschedule';
            }
            $actions[] = 'decline_reschedule';
        }
        // Nothing to propose or withdraw: the doctor's and clinic's side is not asked at all.
        $movable = $proposal !== null || AppointmentRescheduling::refusal($appointment, window: false) === null;
        $provider = $movable ? $this->proposals->providerParty($user, $appointment) : null;
        if ($provider !== null && $proposal !== null) {
            $actions[] = 'withdraw_reschedule';
        } elseif ($provider !== null && $this->proposals->mayPropose($provider, $appointment)) {
            $actions[] = 'propose_reschedule';
        }
        // Asked only of a waiting booking, so other reads cost nothing more.
        if (AppointmentActions::waitingUntil($appointment)?->isFuture() === true && $this->cancellations->approverParty($user, $appointment) !== null) {
            array_push($actions, 'approve', 'decline');
        }
        if ($this->cancellations->mayWaive($user, $appointment)) {
            $actions[] = 'waive_fee';
        }
        foreach ($this->deskActions($user, $appointment, $from) as $name) {
            if (! $ownVisit()) {
                $actions[] = $name;
            }
        }

        return [...$actions, ...$this->clinicPayments->deskActions($user, $appointment->id)];
    }

    /**
     * Check-in, no-show and completion as the status and the caller's capacity allow them; the caller still leaves them out on one's own
     * visit, as the actions themselves do.
     *
     * @return list<string>
     */
    private function deskActions(User $user, Appointment $appointment, AppointmentStatus $from): array
    {
        $stands = fn (string $permission) => match ($this->access->providerParty($user, $appointment, $permission)) {
            CancellationParty::Clinic => true,
            CancellationParty::Doctor => $this->access->doctorStillAssigned($appointment),
            default => false,
        };
        $names = [];
        $open = array_filter(['check_in' => AppointmentStatus::CheckedIn, 'no_show' => AppointmentStatus::NoShow],
            fn (AppointmentStatus $to, string $name) => AppointmentStateMachine::allows($from, $to)
                && ($name !== 'no_show' || $appointment->getAttribute('consultation_type') !== 'ONLINE'), ARRAY_FILTER_USE_BOTH);
        if ($open !== [] && $stands('appointments.cancel')) {
            $names = array_keys($open);
        }
        if (in_array($from, [AppointmentStatus::CheckedIn, AppointmentStatus::InProgress], true) && CarbonImmutable::now()->gte($appointment->starts_at)
            && $stands('appointments.complete') && ! $this->consultations->awaitsEnd($appointment->id)) {
            $names[] = 'complete';
        }

        return $names;
    }

    /** @param Builder<Appointment> $query */
    private function forDoctor(Builder $query, User $user): void
    {
        $doctorId = $this->access->doctorId($user, 'appointments.view');
        abort_if($doctorId === null, 403, 'Only a doctor can list their own appointments this way.');
        $query->where('doctor_profile_id', $doctorId);
    }

    /** @param Builder<Appointment> $query */
    private function forClinic(Builder $query, User $user, string $clinicId): void
    {
        $locations = $this->access->memberLocationIds($user, 'appointments.view', $clinicId);
        abort_if($locations === [], 403, 'You do not have access to this clinic.');
        $query->whereIn('clinic_location_id', $locations);
    }
}
