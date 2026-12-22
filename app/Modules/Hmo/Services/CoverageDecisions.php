<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Appointments\Contracts\CoverageAppointments;
use App\Modules\Appointments\DTOs\CoverageAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Audit\Contracts\RecordsConsents;
use App\Modules\Audit\Enums\ConsentType;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use App\Shared\Enums\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The clinic's manual coverage answer and the patient's consent to pay instead (§12.10, §15). No money moves here: a rejected check charges
 * nothing, and only the patient's consent makes the booking payable. Lock order: hold, appointment, check, membership.
 */
final class CoverageDecisions
{
    private const PERMISSION = 'hmos.verify_coverage';

    /** A walk-in that can still be seen (a skipped one can be called back). */
    private const OPEN_ENTRIES = ['REGISTERED', 'WAITING', 'CALLED', 'IN_CONSULTATION', 'SKIPPED'];

    private const FAILED = ['REJECTED', 'UNAVAILABLE'];

    public function __construct(
        private readonly CoverageAppointments $appointments,
        private readonly ClinicAccess $clinics,
        private readonly RecordsAudit $audit,
        private readonly RecordsConsents $consents,
    ) {}

    /**
     * The checks of one location, oldest first. Only live visits: an ended appointment or queue entry needs no answer.
     *
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function forLocation(User $user, string $locationId, ?string $status, int $page): LengthAwarePaginator
    {
        if (! $this->clinics->allowsAtLocation($user, self::PERMISSION, $locationId)) {
            throw new AuthorizationException;
        }
        $perPage = (int) config('hmo.limits.coverage_list_per_page');
        $base = $this->query()->where('c.clinic_location_id', $locationId)->where('c.status', $status ?? 'PENDING')
            ->where(fn ($q) => $q->whereIn('a.status', array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live()))
                ->orWhereIn('e.status', ['REGISTERED', 'WAITING', 'CALLED', 'IN_CONSULTATION']));
        $total = (clone $base)->count();
        $rows = $base->orderBy('c.created_at')->orderBy('c.id')->forPage($page, $perPage)->get($this->columns())->all();

        return new LengthAwarePaginator($rows, $total, $perPage, $page);
    }

    /** @param  array{status: string, loa_reference?: string|null, notes?: string|null}  $data */
    public function decide(User $user, string $id, array $data): \stdClass
    {
        $seen = DB::table('hmo_coverage_checks')->where('id', $id)->first();
        // Not found, rather than refused, for anyone without authority at the location.
        if ($seen === null || ! $this->clinics->allowsAtLocation($user, self::PERMISSION, $seen->clinic_location_id)) {
            throw HmoRefused::notFound('The coverage check');
        }
        $status = $data['status'];

        $this->locked(function () use ($user, $id, $data, $status, $seen) {
            $appointment = $seen->appointment_id === null ? null : $this->appointments->lock($seen->appointment_id);
            $entry = $seen->walkin_queue_entry_id === null ? null
                : DB::table('walkin_queue_entries')->where('id', $seen->walkin_queue_entry_id)->sharedLock()->first(['status', 'patient_profile_id']);
            $check = DB::table('hmo_coverage_checks')->where('id', $id)->lockForUpdate()->first() ?? throw HmoRefused::notFound('The coverage check');

            $patient = $appointment->patientProfileId ?? $entry?->patient_profile_id;
            if ($patient !== null && $this->appointments->mayActForPatient($user, $patient)) {
                throw new HmoRefused('conflict_of_interest', 'Somebody else must confirm your own coverage.', ErrorCode::Forbidden);
            }
            if (! in_array($check->status, ['PENDING', 'UNAVAILABLE'], true) || $check->self_pay_fallback_consent_id !== null) {
                throw new HmoRefused('coverage_already_decided', 'This coverage check was already answered.');
            }
            $waiting = $appointment === null ? in_array($entry?->status, self::OPEN_ENTRIES, true) : $appointment->awaitsCoverage();
            if (! $waiting) {
                throw new HmoRefused('coverage_closed', 'This visit is no longer waiting for a coverage answer.');
            }
            if ($status === 'VERIFIED' && DB::table('hmo_memberships')->where('id', $check->hmo_membership_id)->sharedLock()->value('retired_at') !== null) {
                throw new HmoRefused('membership_retired', 'The patient removed this HMO card. It cannot be confirmed.');
            }

            DB::table('hmo_coverage_checks')->where('id', $id)->update([
                'status' => $status, 'checked_by' => $user->id, 'checked_at' => now(), 'updated_at' => now(),
                'loa_reference_encrypted' => isset($data['loa_reference']) ? Crypt::encryptString($data['loa_reference']) : null,
                'notes_encrypted' => isset($data['notes']) ? Crypt::encryptString($data['notes']) : null,
            ]);
            $this->audit->record('hmo.coverage_decided', 'hmo_coverage_check', $id, ['from' => $check->status, 'to' => $status]);
            if ($appointment === null) {
                return;
            }
            if ($status === 'VERIFIED') {
                $this->appointments->confirmCovered($appointment->id, $user, $this->actorType($user));
            } else {
                $this->appointments->coverageNeedsAttention($appointment->id);
            }
        });

        return $this->find($id);
    }

    /**
     * The patient agrees to pay the fee shown because coverage failed (§15). The booking becomes an ordinary unpaid self-pay one.
     *
     * @return string the appointment id
     */
    public function consentToSelfPay(User $user, string $id, int $acceptedFee): string
    {
        $seen = DB::table('hmo_coverage_checks')->where('id', $id)->whereNotNull('appointment_id')->first(['appointment_id']);
        $patient = $seen === null ? null : DB::table('appointments')->where('id', $seen->appointment_id)->value('patient_profile_id');
        if ($seen === null || $patient === null || ! $this->appointments->mayActForPatient($user, (string) $patient)) {
            throw HmoRefused::notFound('The coverage check');
        }

        $this->locked(function () use ($user, $id, $acceptedFee, $seen) {
            /** @var CoverageAppointment $appointment */
            $appointment = $this->appointments->lock($seen->appointment_id);
            $check = DB::table('hmo_coverage_checks')->where('id', $id)->lockForUpdate()->first() ?? throw HmoRefused::notFound('The coverage check');
            if (! in_array($check->status, self::FAILED, true)) {
                throw new HmoRefused('coverage_not_failed', 'Paying yourself is offered only when the clinic could not confirm coverage.');
            }
            if ($check->self_pay_fallback_consent_id !== null || ! $appointment->awaitsCoverage()) {
                throw new HmoRefused('coverage_closed', 'This booking can no longer be changed. Please book again.');
            }
            // The client's number never sets a price: it only proves which fee the patient was shown.
            if ($acceptedFee !== $appointment->feeAmount) {
                throw new HmoRefused('fee_changed', 'The fee is different from the one you accepted. Review it and confirm again.');
            }
            $consent = $this->consents->record($user->id, ConsentType::SelfPayFallback, (string) config('hmo.self_pay_consent_version'), true, $appointment->patientProfileId);
            DB::table('hmo_coverage_checks')->where('id', $id)->update(['self_pay_fallback_consent_id' => $consent, 'updated_at' => now()]);
            $this->audit->record('hmo.self_pay_consented', 'hmo_coverage_check', $id, ['appointment_id' => $appointment->id, 'fee_amount' => $appointment->feeAmount]);
            $this->appointments->switchToSelfPay($appointment->id, $user);
        });

        return $seen->appointment_id;
    }

    /** @param  \Closure(): void  $work */
    private function locked(\Closure $work): void
    {
        try {
            LockTimeoutTransaction::run((int) config('hmo.lock_timeout_ms'), $work);
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new HmoRefused('busy', 'Another change to this booking is in progress. Try again.', ErrorCode::ConcurrentModification);
            }
            throw $e;
        }
    }

    private function actorType(User $user): string
    {
        return $user->hasRole('ADMIN') ? 'ADMIN' : 'STAFF';
    }

    private function find(string $id): \stdClass
    {
        return $this->query()->where('c.id', $id)->first($this->columns()) ?? throw HmoRefused::notFound('The coverage check');
    }

    private function query(): Builder
    {
        return DB::table('hmo_coverage_checks as c')->join('hmo_memberships as m', 'm.id', '=', 'c.hmo_membership_id')
            ->leftJoin('hmos as h', 'h.id', '=', 'm.hmo_id')->leftJoin('hmo_plans as p', 'p.id', '=', 'm.hmo_plan_id')
            ->leftJoin('appointments as a', 'a.id', '=', 'c.appointment_id')->leftJoin('walkin_queue_entries as e', 'e.id', '=', 'c.walkin_queue_entry_id')
            ->join('patient_profiles as pp', 'pp.id', '=', 'm.patient_profile_id');
    }

    /** @return list<string> the card number never leaves the database except masked */
    private function columns(): array
    {
        return ['c.id', 'c.appointment_id', 'c.walkin_queue_entry_id', 'c.clinic_location_id', 'c.status', 'c.loa_required', 'c.checked_at', 'c.expires_at', 'c.created_at',
            'h.canonical_name as hmo_name', 'p.plan_name', 'm.membership_number_last4', 'pp.first_name', 'pp.last_name',
            'a.reference_code', 'a.starts_at', 'e.queue_number'];
    }
}
