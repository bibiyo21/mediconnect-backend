<?php

namespace App\Modules\Accreditation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One status change.
 *
 * @property \stdClass $resource
 */
final class AccreditationEventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'from' => $r->from_status === null ? null : (string) $r->from_status,
            'to' => (string) $r->to_status,
            'actor_id' => $r->actor_id === null ? null : (string) $r->actor_id,
            'reason' => $r->reason === null ? null : (string) $r->reason,
            'occurred_at' => (string) $r->occurred_at,
        ];
    }
}
