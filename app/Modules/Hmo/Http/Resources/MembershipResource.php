<?php

namespace App\Modules\Hmo\Http\Resources;

use App\Modules\Hmo\Models\HmoMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A card as its owner sees it. The number is always masked. A card under a pending submission is never shown as an accredited HMO, and no
 * card promises coverage: confirmation is manual (§12.10).
 *
 * @property \stdClass $resource
 */
final class MembershipResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var HmoMembership $m */
        $m = $this->resource->membership;
        $until = $m->getAttribute('valid_until');

        return [
            'id' => $m->id,
            'patient_profile_id' => $m->patient_profile_id,
            'hmo' => $m->hmo_id === null ? null : ['id' => (string) $this->resource->hmo_id, 'name' => (string) $this->resource->hmo_name, 'listed' => (bool) $this->resource->hmo_listed, 'regulator_not_listed' => (bool) $this->resource->hmo_regulator_not_listed],
            'submission' => $m->hmo_submission_id === null ? null : ['id' => $m->hmo_submission_id, 'submitted_name' => $this->resource->submitted_name, 'status' => (string) $this->resource->submission_status, 'pending_review' => in_array($this->resource->submission_status, ['PENDING_REVIEW', 'NEEDS_INFO'], true)],
            'plan' => $m->getAttribute('hmo_plan_id') === null ? null : ['id' => (string) $m->getAttribute('hmo_plan_id'), 'name' => $this->resource->plan_name],
            'membership_number_masked' => '••••'.($m->membership_number_last4 ?? ''),
            'member_name' => $m->member_name_encrypted,
            /** @var string|null */
            'relationship_to_principal' => $m->getAttribute('relationship_to_principal'),
            /** @var string|null */
            'principal_member_id' => $m->getAttribute('principal_member_id'),
            'valid_from' => $m->getAttribute('valid_from')?->toDateString(),
            'valid_until' => $until?->toDateString(),
            'expired' => $until !== null && $until->toDateString() < now('Asia/Manila')->toDateString(),
            'verification_status' => $m->verification_status,
            'coverage_requires_manual_confirmation' => true,
        ];
    }
}
