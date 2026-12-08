<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\AppointmentPaymentOffer;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Models\AppointmentStatusHistory;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Doctors\Models\DoctorService;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;

/** Reads are scoped in the query itself, so rows the caller has no standing for are never loaded (rbac-permissions.md §1). */
final class AppointmentReader
{
    private const PAGE = 20;

    public function __construct(private readonly AppointmentAccess $access, private readonly AppointmentPaymentOffer $payments) {}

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
    public function present(array $appointments): array
    {
        $ids = fn (string $column) => array_values(array_unique(array_filter(array_map(fn (Appointment $a) => $a->getAttribute($column), $appointments))));
        $patients = PatientProfile::query()->withTrashed()->whereIn('id', $ids('patient_profile_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $doctors = DoctorProfile::query()->whereIn('id', $ids('doctor_profile_id'))->get(['id', 'display_name'])->keyBy('id');
        $locations = ClinicLocation::query()->with('clinic')->whereIn('id', $ids('clinic_location_id'))->get()->keyBy('id');
        $services = DoctorService::query()->whereIn('id', $ids('doctor_service_id'))->get(['id', 'name'])->keyBy('id');
        $holds = AppointmentSlotReservation::query()->whereIn('appointment_id', array_map(fn (Appointment $a) => $a->id, $appointments))->where('status', 'ACTIVE')->get()->keyBy('appointment_id');

        return array_map(fn (Appointment $a) => [
            'appointment' => $a,
            'patient' => $patients->get($a->patient_profile_id),
            'doctor' => $doctors->get($a->doctor_profile_id),
            'location' => $a->clinic_location_id === null ? null : $locations->get($a->clinic_location_id),
            'service' => $services->get($a->getAttribute('doctor_service_id')),
            'hold' => $holds->get($a->id),
        ], $appointments);
    }

    /**
     * One appointment with its history and the actions open to this caller.
     *
     * @return array<string, mixed>
     */
    public function detail(User $user, Appointment $appointment): array
    {
        return [
            ...$this->present([$appointment])[0],
            'history' => array_values(AppointmentStatusHistory::query()->where('appointment_id', $appointment->id)->orderBy('id')->get()->all()),
            'allowed_actions' => $this->allowedActions($user, $appointment),
        ];
    }

    /** @return list<string> */
    private function allowedActions(User $user, Appointment $appointment): array
    {
        $from = AppointmentStatus::from($appointment->status);
        $actions = $this->payments->offered($user, $appointment->id) ? ['pay'] : [];
        $party = $this->access->party($user, $appointment, 'appointments.cancel');
        if ($party !== null && AppointmentStateMachine::allows($from, AppointmentStatus::Cancelled)
            && ($party !== CancellationParty::Patient || AppointmentStateMachine::patientMayCancel($appointment))) {
            $actions[] = 'cancel';
        }
        if ($this->access->party($user, $appointment, 'appointments.reschedule') === CancellationParty::Patient && AppointmentRescheduling::refusal($appointment) === null) {
            $actions[] = 'reschedule';
        }
        $desk = $this->access->providerParty($user, $appointment, 'appointments.cancel');
        if ($desk === CancellationParty::Clinic || ($desk === CancellationParty::Doctor && $this->access->doctorStillAssigned($appointment))) {
            foreach (['check_in' => AppointmentStatus::CheckedIn, 'no_show' => AppointmentStatus::NoShow] as $name => $to) {
                if (AppointmentStateMachine::allows($from, $to)) {
                    $actions[] = $name;
                }
            }
        }

        return $actions;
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
