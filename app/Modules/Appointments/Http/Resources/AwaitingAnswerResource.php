<?php

namespace App\Modules\Appointments\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What waits for the caller's answer: how many, the nearest deadline and, when asked for, the rows. */
final class AwaitingAnswerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var CarbonImmutable|null $nearest */
        $nearest = $this->resource['nearest_confirm_by'];
        /** @var list<array<string, mixed>>|null $rows */
        $rows = $this->resource['rows'];

        return [
            /**
             * At most 100: 100 means 100 or more.
             *
             * @var int
             */
            'count' => $this->resource['count'],
            /** @var string|null */
            'nearest_confirm_by' => $nearest?->toIso8601ZuluString(),
            /** The first 20 by deadline; left out with `rows=0`. */
            'appointments' => $this->when($rows !== null, fn () => AppointmentResource::collection($rows ?? [])),
        ];
    }
}
