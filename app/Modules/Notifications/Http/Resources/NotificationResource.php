<?php

namespace App\Modules\Notifications\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One in-app notification of the signed-in user. `data` holds identifiers only.
 *
 * @property \stdClass $resource a `notifications` row
 */
final class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray($request): array
    {
        /** @var array<string, string> $data */
        $data = json_decode((string) $this->resource->data, true) ?: [];

        // An allow list: whatever else a sender stores (texts, names) never goes out as an "identifier".
        $identifiers = array_filter($data, fn (string $key): bool => str_ends_with($key, '_id'), ARRAY_FILTER_USE_KEY);

        return [
            'id' => (string) $this->resource->id,
            'type' => (string) $this->resource->type,
            'title' => (string) ($data['title'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            /** @var array<string, string> Identifiers only, for example `appointment_id`. An object, `{}` when there are none. */
            'data' => $identifiers === [] ? new \stdClass : $identifiers,
            'read_at' => $this->resource->read_at === null ? null : CarbonImmutable::parse((string) $this->resource->read_at)->toIso8601ZuluString(),
            'created_at' => CarbonImmutable::parse((string) $this->resource->created_at)->toIso8601ZuluString(),
        ];
    }
}
