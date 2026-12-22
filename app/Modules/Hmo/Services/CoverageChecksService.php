<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Hmo\DTOs\CoverageRequest;
use App\Modules\Hmo\Exceptions\HmoRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CoverageChecksService implements CoverageChecks
{
    public function __construct(private readonly HmoEligibility $eligibility, private readonly RecordsAudit $audit) {}

    public function prepare(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest
    {
        $card = DB::table('hmo_memberships')->where('id', $membershipId)->where('patient_profile_id', $patientProfileId)->sharedLock()->first();
        if ($card === null) {
            throw $this->refused('membership_not_found', 'Choose a saved HMO card of this patient.');
        }
        if ($card->retired_at !== null) {
            throw $this->refused('membership_retired', 'This HMO card was removed. Choose another one.');
        }
        if ($card->hmo_id === null) {
            throw $this->refused('membership_pending_organization', 'This HMO is still waiting for review, so it cannot be used to book yet.');
        }
        if (($card->valid_from !== null && $card->valid_from > $date) || ($card->valid_until !== null && $card->valid_until < $date)) {
            throw $this->refused('membership_not_valid_on_date', 'This HMO card is not valid on the date of the visit.');
        }
        $acceptance = $this->eligibility->acceptance($doctorId, $locationId, $consultationType, $card->hmo_id, $card->hmo_plan_id, $date);
        if (! $acceptance['accepted']) {
            throw $this->refused('hmo_not_accepted', 'This doctor is not confirmed to accept this HMO here on that date.');
        }
        if (! $this->eligibility->accredited($locationId, $card->hmo_id, $date)) {
            throw $this->refused('clinic_not_accredited', 'This clinic location is not confirmed as accredited by this HMO on that date.');
        }

        $plan = $card->hmo_plan_id === null ? null : DB::table('hmo_plans')->where('id', $card->hmo_plan_id)->value('plan_name');

        return new CoverageRequest($membershipId, $patientProfileId, $acceptance['loa_required'], $card->membership_number_last4, $plan, $card->valid_from, $card->valid_until);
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
        foreach (DB::table('hmo_coverage_checks as c')->join('hmo_memberships as m', 'm.id', '=', 'c.hmo_membership_id')->leftJoin('hmos as h', 'h.id', '=', 'm.hmo_id')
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

    public function summary(string $appointmentId): ?array
    {
        $row = DB::table('hmo_coverage_checks')->where('appointment_id', $appointmentId)->first(['id', 'status', 'loa_required', 'checked_at', 'self_pay_fallback_consent_id']);
        if ($row === null) {
            return null;
        }
        $at = fn (?string $time) => $time === null ? null : CarbonImmutable::parse($time)->utc()->toIso8601ZuluString();

        return ['id' => $row->id, 'status' => $row->status, 'loa_required' => $row->loa_required, 'checked_at' => $at($row->checked_at), 'self_pay_consented' => $row->self_pay_fallback_consent_id !== null];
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
