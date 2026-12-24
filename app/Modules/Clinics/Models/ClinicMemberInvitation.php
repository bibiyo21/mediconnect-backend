<?php

namespace App\Modules\Clinics\Models;

use App\Modules\Clinics\Enums\InvitationStatus;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A waiting invitation to an email or mobile; it grants nothing (clinic_members is the source of truth for access, D-17).
 *
 * @property string $id
 * @property string $clinic_id
 * @property string|null $clinic_location_id
 * @property string $member_role
 * @property string $contact_type
 * @property string|null $contact_hash keyed hash of the address; null once closed
 * @property string|null $contact_encrypted what the clinic typed (decrypted by the cast); null once closed
 * @property InvitationStatus $status
 * @property string $invited_by
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $created_at
 * @property-read Clinic $clinic
 * @property-read ClinicLocation|null $location
 * @property-read User|null $inviter null once the account is deleted
 */
class ClinicMemberInvitation extends Model
{
    use HasUuids;

    protected $hidden = ['contact_hash', 'contact_encrypted'];

    protected function casts(): array
    {
        return [
            'contact_encrypted' => 'encrypted', 'status' => InvitationStatus::class,
            'expires_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime',
        ];
    }

    /** Still inside its lifetime, and either unanswered or declined: what the clinic sees as waiting. */
    public function isWaiting(): bool
    {
        return in_array($this->status, [InvitationStatus::Pending, InvitationStatus::Declined], true) && $this->expires_at->isFuture();
    }

    /** The invited person can still accept or decline. */
    public function isOpen(): bool
    {
        return $this->status === InvitationStatus::Pending && $this->expires_at->isFuture();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query->whereIn('status', [InvitationStatus::Pending->value, InvitationStatus::Declined->value])->where('expires_at', '>', now());
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicLocation, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(ClinicLocation::class, 'clinic_location_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
