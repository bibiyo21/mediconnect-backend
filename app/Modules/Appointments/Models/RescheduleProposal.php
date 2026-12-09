<?php

namespace App\Modules\Appointments\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A new time a doctor or clinic offers for a booked appointment (D-22b). The time itself is the hold `reservation_id`.
 *
 * @property string $id
 * @property string $appointment_id
 * @property string $reservation_id
 * @property string $proposed_by_user_id
 * @property string $proposed_by_party
 * @property string $status
 * @property CarbonImmutable $expires_at
 */
class RescheduleProposal extends Model
{
    use HasUuids;

    protected $table = 'appointment_reschedule_proposals';

    protected $guarded = ['*'];

    /** Still waiting for an answer. One past its expiry is closed, even before the expiry job marks it. */
    public static function openFor(string $appointmentId): ?self
    {
        return self::query()->open()->where('appointment_id', $appointmentId)->first();
    }

    /** @param Builder<self> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'PENDING')->where('expires_at', '>', CarbonImmutable::now());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime'];
    }
}
