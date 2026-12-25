<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\DoctorClinicAssignment;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Patients\Models\Dependent;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

/**
 * In which capacity a user stands to an appointment, judged now (rbac-permissions.md §5): the patient or an AUTHORIZED guardian (O), the
 * appointment's doctor (SD), or a clinic member at its location (AC). Global roles get no standing here: platform monitoring is
 * /admin/appointments (later). A user with no standing gets 404, so the appointment's existence is not revealed.
 */
final class AppointmentAccess
{
    public function __construct(private readonly ClinicAccess $clinics) {}

    public function mayActForPatient(User $user, string $patientProfileId): bool
    {
        $profile = PatientProfile::query()->find($patientProfileId);

        return $profile !== null && Gate::forUser($user)->allows('view', $profile);
    }

    /**
     * Whether the appointment is the user's own business: they made the booking (also for a person they no longer act for, review book12
     * B-2), or they are or act for the patient. Nobody takes a desk action on such a visit.
     */
    public function isOwnVisit(User $user, Appointment $appointment): bool
    {
        return $appointment->getAttribute('booked_by_user_id') === $user->id || $this->mayActForPatient($user, $appointment->patient_profile_id);
    }

    /** @return list<string> the user's own profile and those of dependants they are authorized for */
    public function patientProfileIds(User $user): array
    {
        $own = PatientProfile::query()->where('user_id', $user->id)->pluck('id')->all();
        $dependants = Dependent::authorized()->whereHas('guardian', fn ($q) => $q->where('user_id', $user->id))->pluck('dependent_patient_profile_id')->all();

        return array_values(array_unique(array_map('strval', [...$own, ...$dependants])));
    }

    /** @return list<string> accounts to tell about the patient's appointment: their own and their current guardians */
    public function patientUserIds(string $patientProfileId): array
    {
        $own = PatientProfile::query()->whereKey($patientProfileId)->value('user_id');
        $guardians = Dependent::authorized()->where('dependent_patient_profile_id', $patientProfileId)->with('guardian')->get()->map(fn (Dependent $d) => $d->guardian?->user_id);

        return array_values(array_unique(array_filter([$own, ...$guardians->all()], fn ($id) => is_string($id))));
    }

    /** The user's doctor profile id, only when their DOCTOR role itself holds the permission. */
    public function doctorId(User $user, string $permission): ?string
    {
        if (! $user->hasRole('DOCTOR') || Role::query()->where('name', 'DOCTOR')->first()?->permissions()->where('name', $permission)->exists() !== true) {
            return null;
        }
        $id = DoctorProfile::query()->where('user_id', $user->id)->value('id');

        return is_string($id) ? $id : null;
    }

    /** @return list<string> locations of the clinic where the user is a member whose clinic role holds the permission */
    public function memberLocationIds(User $user, string $permission, string $clinicId): array
    {
        return array_values(array_filter($this->clinics->allowedLocationIds($user, $permission, $clinicId),
            fn (string $locationId) => $this->clinics->memberAllowsAtLocation($user, $permission, $locationId)));
    }

    /**
     * The capacity in which the user may use the permission on this appointment, or null. A user with several (a doctor booking for their
     * own child) acts as the patient first.
     */
    public function party(User $user, Appointment $appointment, string $permission): ?CancellationParty
    {
        if ($user->can($permission) && $this->mayActForPatient($user, $appointment->patient_profile_id)) {
            return CancellationParty::Patient;
        }

        return $this->providerParty($user, $appointment, $permission);
    }

    /** Doctor or clinic standing only. */
    public function providerParty(User $user, Appointment $appointment, string $permission): ?CancellationParty
    {
        if ($this->doctorId($user, $permission) === $appointment->doctor_profile_id) {
            return CancellationParty::Doctor;
        }
        if ($appointment->clinic_location_id !== null && $this->clinics->memberAllowsAtLocation($user, $permission, $appointment->clinic_location_id)) {
            return CancellationParty::Clinic;
        }

        return null;
    }

    /**
     * A doctor whose assignment at the location ended no longer runs its front desk (check-in, no-show, complete). An ONLINE appointment has no
     * location (clinic_location_id NULL) and no clinic party, so its own doctor always stands (review-complete-grant B-L1).
     */
    public function doctorStillAssigned(Appointment $appointment): bool
    {
        if ($appointment->clinic_location_id === null) {
            return true;
        }

        return DoctorClinicAssignment::query()->where('doctor_profile_id', $appointment->doctor_profile_id)
            ->where('clinic_location_id', $appointment->clinic_location_id)->where('status', 'ACTIVE')->exists();
    }
}
