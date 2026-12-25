<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Appointments\Contracts\CoverageAppointments;
use App\Modules\Appointments\DTOs\CoverageAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Audit\Contracts\RecordsConsents;
use App\Modules\Audit\Enums\ConsentType;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Hmo\Contracts\WalkInCoverageHints;
use App\Modules\Hmo\DTOs\CoverageRequest;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use App\Shared\Enums\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The clinic's manual coverage answer and the patient's consent to pay instead (§12.10, §15). No money moves here and no answer changes the
 * visit (owner decision 2026-12-22): a rejection only tells the patient, who may consent to pay or cancel. Lock order, shared by every writer (move, erasure):
 * appointment, check, membership.
 */
final class CoverageDecisions
{
    private const PERMISSION = 'hmos.verify_coverage';

    /** A walk-in that can still be seen (a skipped one can be called back). */
    public const OPEN_ENTRIES = ['REGISTERED', 'WAITING', 'CALLED', 'IN_CONSULTATION', 'SKIPPED'];

    private const FAILED = ['REJECTED', 'UNAVAILABLE'];

    public function __construct(
        private readonly CoverageAppointments $appointments,
        private readonly ClinicAccess $clinics,
        private readonly RecordsAudit $audit,
        private readonly RecordsConsents $consents,
        private readonly CoverageChecks $checks,
        private readonly WalkInCoverageHints $hints,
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
                ->orWhereIn('e.status', self::OPEN_ENTRIES));
        $total = (clone $base)->count();
        $rows = $base->orderBy('c.created_at')->orderBy('c.id')->forPage($page, $perPage)->get($this->columns())->all();

        // Patient names and visit times are read here (§26.2): who, where and how many, never whose.
        $this->audit->record('hmo.coverage_checks_viewed', 'clinic_location', $locationId, ['count' => count($rows)]);

        return new LengthAwarePaginator($this->explain($rows), $total, $perPage, $page);
    }

    /** @param  array{status: string, expected_starts_at?: string|null, loa_reference?: string|null, notes?: string|null}  $data */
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
                : DB::table('walkin_queue_entries')->where('id', $seen->walkin_queue_entry_id)->sharedLock()->first(['status', 'patient_profile_id', 'walkin_queue_id']);
            $check = DB::table('hmo_coverage_checks')->where('id', $id)->lockForUpdate()->first() ?? throw HmoRefused::notFound('The coverage check');

            $patient = $appointment->patientProfileId ?? $entry?->patient_profile_id;
            if (($appointment !== null && $appointment->bookedByUserId === $user->id) || ($patient !== null && $this->appointments->mayActForPatient($user, $patient))) {
                throw new HmoRefused('conflict_of_interest', 'Somebody else must confirm your own coverage.', ErrorCode::Forbidden);
            }
            if (! in_array($check->status, ['PENDING', 'UNAVAILABLE'], true) || $check->self_pay_fallback_consent_id !== null) {
                throw new HmoRefused('coverage_already_decided', 'This coverage check was already answered.');
            }
            $waiting = $appointment === null ? in_array($entry?->status, self::OPEN_ENTRIES, true) : $appointment->isOpen();
            if (! $waiting) {
                throw new HmoRefused('coverage_closed', 'This visit is no longer waiting for a coverage answer.');
            }
            // The answer is about one date: compared under the appointment lock, which a move also takes.
            if ($appointment !== null) {
                $expected = $data['expected_starts_at'] ?? null;
                if ($expected === null) {
                    throw HmoRefused::field('expected_starts_at', 'expected_starts_at_required', 'Send the visit time this answer is for.');
                }
                if (! CarbonImmutable::parse($expected)->equalTo($appointment->startsAt)) {
                    throw new HmoRefused('visit_moved', 'This visit was moved. Check the new date with the HMO and answer again.');
                }
            }
            $loaRequired = $check->loa_required;
            if ($status === 'VERIFIED') {
                $eligible = $this->assertStillEligible($check, (string) $patient, $appointment === null
                    ? (string) DB::table('walkin_queues')->where('id', $entry?->walkin_queue_id)->value('local_date')
                    : $appointment->startsAt->setTimezone($appointment->timezone)->toDateString());
                // A visit moved while nothing held on its new date has no LOA rule on the check: the one that holds now counts.
                $loaRequired = $loaRequired === true ? true : ($eligible->loaRequired ?? $loaRequired);
                if ($loaRequired === true && trim((string) ($data['loa_reference'] ?? '')) === '') {
                    throw HmoRefused::field('loa_reference', 'loa_reference_required', 'This HMO needs an approval (LOA) reference before coverage can be confirmed.');
                }
            }

            DB::table('hmo_coverage_checks')->where('id', $id)->update([
                'status' => $status, 'checked_by' => $user->id, 'checked_at' => now(), 'updated_at' => now(), 'loa_required' => $loaRequired,
                'loa_reference_encrypted' => isset($data['loa_reference']) ? Crypt::encryptString($data['loa_reference']) : null,
                'notes_encrypted' => isset($data['notes']) ? Crypt::encryptString($data['notes']) : null,
            ]);
            $this->audit->record('hmo.coverage_decided', 'hmo_coverage_check', $id, ['from' => $check->status, 'to' => $status]);
            // The patient may be watching the place screen: a confirmed answer sends no notice, so the screen is told to read again.
            if ($appointment === null) {
                $this->hints->answered((string) $seen->walkin_queue_entry_id);
            }
            if ($status === 'VERIFIED') {
                return;
            }
            // Repeating the same answer tells the patient nothing new.
            if ($check->status !== $status) {
                if ($appointment === null) {
                    $this->appointments->walkInNeedsAttention((string) $patient, (string) $seen->walkin_queue_entry_id);
                } else {
                    $this->appointments->coverageNeedsAttention($appointment->id);
                }
            }
        });

        return $this->find($id);
    }

    /**
     * The patient agrees to pay the fee shown because coverage failed (§15). Only the consent is recorded: the visit stays as it is and
     * the fee is settled at the clinic.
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
            if ($check->self_pay_fallback_consent_id !== null || ! $appointment->isOpen()) {
                throw new HmoRefused('coverage_closed', 'This booking can no longer be changed.');
            }
            // The client's number never sets a price: it only proves which fee the patient was shown.
            if ($acceptedFee !== $appointment->feeAmount) {
                throw new HmoRefused('fee_changed', 'The fee is different from the one you accepted. Review it and confirm again.');
            }
            $consent = $this->consents->record($user->id, ConsentType::SelfPayFallback, (string) config('hmo.self_pay_consent_version'), true, $appointment->patientProfileId);
            DB::table('hmo_coverage_checks')->where('id', $id)->update(['self_pay_fallback_consent_id' => $consent, 'updated_at' => now()]);
            $this->audit->record('hmo.self_pay_consented', 'hmo_coverage_check', $id, ['appointment_id' => $appointment->id, 'fee_amount' => $appointment->feeAmount]);
        });

        return $seen->appointment_id;
    }

    /** The card, the doctor's acceptance and the accreditation must still hold when the clinic confirms, not only when the visit was booked. */
    private function assertStillEligible(\stdClass $check, string $patientProfileId, string $date): CoverageRequest
    {
        try {
            return $this->checks->recheck($check->hmo_membership_id, $patientProfileId, $check->doctor_profile_id, $check->clinic_location_id, 'IN_PERSON', $date);
        } catch (HmoRefused $e) {
            throw new HmoRefused($e->reasonCode(), $e->getMessage());
        }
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

    private function find(string $id): \stdClass
    {
        return $this->explain([$this->query()->where('c.id', $id)->first($this->columns()) ?? throw HmoRefused::notFound('The coverage check')])[0];
    }

    /**
     * @param  array<int, \stdClass>  $rows
     * @return array<int, \stdClass> each with the reason it could not be confirmed now, or null
     */
    private function explain(array $rows): array
    {
        $reasons = $this->checks->blockingReasons(array_values(array_map(fn (\stdClass $r) => (string) $r->id, $rows)));
        foreach ($rows as $row) {
            $row->blocking_reason = $reasons[(string) $row->id] ?? null;
        }

        return $rows;
    }

    private function query(): Builder
    {
        return DB::table('hmo_coverage_checks as c')->join('hmo_memberships as m', 'm.id', '=', 'c.hmo_membership_id')
            ->leftJoin('hmo_redirects as r', 'r.old_hmo_id', '=', 'm.hmo_id')->leftJoin('hmos as h', 'h.id', '=', DB::raw('COALESCE(r.new_hmo_id, m.hmo_id)'))
            ->leftJoin('appointments as a', 'a.id', '=', 'c.appointment_id')->leftJoin('walkin_queue_entries as e', 'e.id', '=', 'c.walkin_queue_entry_id')
            ->join('patient_profiles as pp', 'pp.id', '=', 'm.patient_profile_id');
    }

    /** @return list<string> the card number never leaves the database except masked */
    private function columns(): array
    {
        return ['c.id', 'c.appointment_id', 'c.walkin_queue_entry_id', 'c.clinic_location_id', 'c.status', 'c.loa_required', 'c.checked_at', 'c.created_at', 'c.self_pay_fallback_consent_id',
            'h.canonical_name as hmo_name', 'c.card_plan_name as plan_name', 'c.card_last4 as membership_number_last4', 'pp.first_name', 'pp.last_name',
            'a.reference_code', 'a.starts_at', 'e.queue_number'];
    }
}
