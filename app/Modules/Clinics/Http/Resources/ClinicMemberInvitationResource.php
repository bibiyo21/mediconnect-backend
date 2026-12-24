<?php

namespace App\Modules\Clinics\Http\Resources;

use App\Modules\Clinics\Models\ClinicMemberInvitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invitation as the clinic sees it: what was typed, the role, the dates. Nothing about any account, and PENDING and DECLINED are both
 * WAITING.
 *
 * @mixin ClinicMemberInvitation
 */
final class ClinicMemberInvitationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ClinicMemberInvitation $i */
        $i = $this->resource;

        return [
            'id' => $i->id,
            /** The email or mobile the clinic typed; null once withdrawn. */
            'contact' => $i->contact_encrypted,
            'member_role' => $i->member_role,
            'clinic_location_id' => $i->clinic_location_id,
            /** @var 'WAITING'|'WITHDRAWN' */
            'status' => $i->isWaiting() ? 'WAITING' : $i->status->value,
            'invited_at' => $i->created_at->toIso8601ZuluString(),
            'expires_at' => $i->expires_at->toIso8601ZuluString(),
        ];
    }
}
