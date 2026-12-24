<?php

namespace App\Modules\Clinics\Http\Resources;

use App\Modules\Clinics\Models\ClinicMemberInvitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invitation as the invited person sees it: the clinic, the place and the role.
 *
 * @mixin ClinicMemberInvitation
 */
final class MyClinicInvitationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ClinicMemberInvitation $i */
        $i = $this->resource;

        return [
            'id' => $i->id,
            'clinic' => ['id' => $i->clinic_id, 'name' => $i->clinic->name],
            /** Null = every location of the clinic. */
            'location' => $i->location === null ? null : ['id' => $i->location->id, 'name' => $i->location->name],
            'member_role' => $i->member_role,
            /** @var 'PENDING'|'ACCEPTED'|'DECLINED' */
            'status' => $i->status->value,
            'invited_at' => $i->created_at->toIso8601ZuluString(),
            'expires_at' => $i->expires_at->toIso8601ZuluString(),
        ];
    }
}
