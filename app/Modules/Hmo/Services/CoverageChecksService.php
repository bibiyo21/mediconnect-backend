<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Hmo\DTOs\CoverageRequest;
use App\Modules\Hmo\Exceptions\HmoRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CoverageChecksService implements CoverageChecks
{
    /** Why a visit cannot be confirmed now, worded for whoever reads the check (staff or patient). */
    private const BLOCKING = [
        'membership_retired' => 'The HMO card was removed.',
        'membership_pending_organization' => 'The HMO is still waiting for review.',
        'membership_not_valid_on_date' => 'The HMO card is not valid on the date of the visit.',
        'hmo_not_accepted' => 'The doctor is not confirmed to accept this HMO here on the date of the visit.',
        'clinic_not_accredited' => 'The clinic location is not confirmed as accredited by this HMO on the date of the visit.',
    ];

    public function __construct(private readonly HmoEligibility $eligibility, private readonly HmoRedirects $redirects, private readonly RecordsAudit $audit) {}

    public function prepare(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest
    {
        $card = $this->lockCard($membershipId, $patientProfileId);
        $request = $this->check($card, $doctorId, $locationId, $consultationType, $date);
        if (DB::table('hmos')->where('id', $this->organization($card))->value('regulatory_status') === 'NOT_LISTED') {
            throw $this->refused('hmo_not_on_register', 'This HMO is not on the regulator\'s current list, so it cannot be used for a new visit. You can still book and pay for the visit yourself.');
        }

        return $request;
    }

    public function recheck(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest
    {
        return $this->check($this->lockCard($membershipId, $patientProfileId), $doctorId, $locationId, $consultationType, $date);
    }

    public function prepareForMove(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest
    {
        $card = $this->lockCard($membershipId, $patientProfileId);
        try {
            return $this->check($card, $doctorId, $locationId, $consultationType, $date);
        } catch (HmoRefused) {
            // Whether an LOA is needed is unknown until the acceptance holds again; the clinic's answer asks for it then.
            return $this->request($card, null);
        }
    }

    private function lockCard(string $membershipId, string $patientProfileId): \stdClass
    {
        return DB::table('hmo_memberships')->where('id', $membershipId)->where('patient_profile_id', $patientProfileId)->sharedLock()->first()
            ?? throw $this->refused('membership_not_found', 'Choose a saved HMO card of this patient.');
    }

    /** A card a merge had to leave behind (the same number is saved at the destination) counts for the organization the old one became. */
    private function organization(\stdClass $card): string
    {
        return $this->redirects->resolve((string) $card->hmo_id)['id'];
    }

    private function check(\stdClass $card, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest
    {
        if ($card->retired_at !== null) {
            throw $this->refused('membership_retired', 'This HMO card was removed. Choose another one.');
        }
        if ($card->hmo_id === null) {
            throw $this->refused('membership_pending_organization', 'This HMO is still waiting for review, so it cannot be used to book yet.');
        }
        if (($card->valid_from !== null && $card->valid_from > $date) || ($card->valid_until !== null && $card->valid_until < $date)) {
            throw $this->refused('membership_not_valid_on_date', 'This HMO card is not valid on the date of the visit.');
        }
        $hmoId = $this->organization($card);
        $acceptance = $this->eligibility->acceptance($doctorId, $locationId, $consultationType, $hmoId, $card->hmo_plan_id, $date);
        if (! $acceptance['accepted']) {
            throw $this->refused('hmo_not_accepted', 'This doctor is not confirmed to accept this HMO here on that date.');
        }
        if (! $this->eligibility->accredited($locationId, $hmoId, $date)) {
            throw $this->refused('clinic_not_accredited', 'This clinic location is not confirmed as accredited by this HMO on that date.');
        }

        return $this->request($card, $acceptance['loa_required']);
    }

    private function request(\stdClass $card, ?bool $loaRequired): CoverageRequest
    {
        $plan = $card->hmo_plan_id === null ? null : DB::table('hmo_plans')->where('id', $card->hmo_plan_id)->value('plan_name');

        return new CoverageRequest($card->id, $card->patient_profile_id, $loaRequired, $card->membership_number_last4, $plan, $card->valid_from, $card->valid_until);
    }

    public function open(CoverageRequest $request, ?string $appointmentId, ?string $walkinEntryId, string $doctorId, string $locationId): string
    {
        $id = (string) Str::uuid7();
        DB::table('hmo_coverage_checks')->insert([
            'id' => $id, 'hmo_membership_id' => $request->membershipId, 'patient_profile_id' => $request->patientProfileId, 'appointment_id' => $appointmentId, 'walkin_queue_entry_id' => $walkinEntryId,
            'doctor_profile_id' => $doctorId, 'clinic_location_id' => $locationId, 'status' => 'PENDING', 'method' => 'MANUAL_CLINIC',
            'loa_required' => $request->loaRequired, ...$this->cardSnapshot($request), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record('hmo.coverage_check_opened', 'hmo_coverage_check', $id, ['appointment_id' => $appointmentId, 'walkin_queue_entry_id' => $walkinEntryId]);

        return $id;
    }

    public function lockForMove(string $appointmentId): bool
    {
        $check = DB::table('hmo_coverage_checks')->where('appointment_id', $appointmentId)->lockForUpdate()->first(['self_pay_fallback_consent_id']);

        return $check !== null && $check->self_pay_fallback_consent_id !== null;
    }

    public function reopen(CoverageRequest $request, string $appointmentId): void
    {
        $check = DB::table('hmo_coverage_checks')->where('appointment_id', $appointmentId)->lockForUpdate()->first(['id', 'status']);
        if ($check === null) {
            return;
        }
        DB::table('hmo_coverage_checks')->where('id', $check->id)->update([
            ...$this->cardSnapshot($request), 'status' => 'PENDING', 'loa_required' => $request->loaRequired, 'loa_reference_encrypted' => null, 'notes_encrypted' => null,
            'checked_by' => null, 'checked_at' => null, 'self_pay_fallback_consent_id' => null, 'updated_at' => now(),
        ]);
        $this->audit->record('hmo.coverage_check_reopened', 'hmo_coverage_check', $check->id, ['from' => $check->status, 'appointment_id' => $appointmentId]);
    }

    public function walkInSummaries(array $entryIds): array
    {
        $out = [];
        foreach (DB::table('hmo_coverage_checks as c')->join('hmo_memberships as m', 'm.id', '=', 'c.hmo_membership_id')->leftJoin('hmo_redirects as r', 'r.old_hmo_id', '=', 'm.hmo_id')->leftJoin('hmos as h', 'h.id', '=', DB::raw('COALESCE(r.new_hmo_id, m.hmo_id)'))
            ->whereIn('c.walkin_queue_entry_id', $entryIds)->get(['c.walkin_queue_entry_id as entry_id', 'c.status', 'h.canonical_name']) as $row) {
            $out[(string) $row->entry_id] = ['status' => (string) $row->status, 'hmo_name' => $row->canonical_name];
        }

        return $out;
    }

    public function close(string $appointmentId): void
    {
        DB::table('hmo_coverage_checks')->where('appointment_id', $appointmentId)->whereIn('status', ['NOT_CHECKED', 'PENDING'])
            ->update(['status' => 'EXPIRED', 'updated_at' => now()]);
    }

    public function failedAppointmentChecks(): Builder
    {
        return DB::table('hmo_coverage_checks')->whereNotNull('appointment_id')->whereIn('status', ['REJECTED', 'UNAVAILABLE'])
            ->selectRaw('appointment_id, self_pay_fallback_consent_id IS NOT NULL AS consented');
    }

    public function summary(string $appointmentId): ?array
    {
        $row = DB::table('hmo_coverage_checks')->where('appointment_id', $appointmentId)->first(['id', 'status', 'loa_required', 'checked_at', 'self_pay_fallback_consent_id']);
        if ($row === null) {
            return null;
        }
        $at = fn (?string $time) => $time === null ? null : CarbonImmutable::parse($time)->utc()->toIso8601ZuluString();

        return ['id' => $row->id, 'status' => $row->status, 'loa_required' => $row->loa_required, 'checked_at' => $at($row->checked_at), 'self_pay_consented' => $row->self_pay_fallback_consent_id !== null,
            'blocking_reason' => $this->blockingReasons([$row->id])[$row->id] ?? null];
    }

    public function blockingReasons(array $checkIds): array
    {
        $rows = DB::table('hmo_coverage_checks as c')->leftJoin('appointments as a', 'a.id', '=', 'c.appointment_id')
            ->leftJoin('walkin_queue_entries as e', 'e.id', '=', 'c.walkin_queue_entry_id')->leftJoin('walkin_queues as q', 'q.id', '=', 'e.walkin_queue_id')
            ->whereIn('c.id', $checkIds)->whereIn('c.status', ['PENDING', 'UNAVAILABLE'])->whereNull('c.self_pay_fallback_consent_id')
            ->where(fn ($live) => $live->whereIn('a.status', array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live()))->orWhereIn('e.status', CoverageDecisions::OPEN_ENTRIES))
            ->get(['c.id', 'c.hmo_membership_id', 'c.patient_profile_id', 'c.doctor_profile_id', 'c.clinic_location_id', 'a.starts_at', 'a.timezone', 'q.local_date']);
        $out = [];
        foreach ($rows as $row) {
            $card = DB::table('hmo_memberships')->where('id', $row->hmo_membership_id)->where('patient_profile_id', $row->patient_profile_id)->first();
            if ($card === null) {
                continue;
            }
            $date = $row->starts_at === null ? (string) $row->local_date : CarbonImmutable::parse($row->starts_at)->setTimezone($row->timezone)->toDateString();
            try {
                $this->check($card, $row->doctor_profile_id, $row->clinic_location_id, 'IN_PERSON', $date);
            } catch (HmoRefused $e) {
                $out[(string) $row->id] = ['code' => $e->reasonCode(), 'message' => self::BLOCKING[$e->reasonCode()] ?? 'Coverage cannot be confirmed for this visit.'];
            }
        }

        return $out;
    }

    /**
     * The card as the clinic is asked about it: a later edit of the card does not rewrite what this check was answered on.
     *
     * @return array<string, string|null>
     */
    private function cardSnapshot(CoverageRequest $request): array
    {
        return ['card_last4' => $request->cardLast4, 'card_plan_name' => $request->planName, 'card_valid_from' => $request->validFrom, 'card_valid_until' => $request->validUntil];
    }

    private function refused(string $reason, string $message): HmoRefused
    {
        return HmoRefused::field('hmo_membership_id', $reason, $message);
    }
}
