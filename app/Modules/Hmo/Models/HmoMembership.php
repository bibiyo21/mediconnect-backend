<?php

namespace App\Modules\Hmo\Models;

use App\Modules\Hmo\ValueObjects\MembershipNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A patient's (or dependent's) HMO membership (§12.7). Names exactly one of an organization or a pending submission. The number is
 * application-encrypted; membership_number_hash is its blind index and membership_number_last4 the only part ever shown. Never log or
 * return the number or its stored forms, or the member's name (CLAUDE.md §32.6).
 *
 * @property string $id
 * @property string $patient_profile_id
 * @property string|null $hmo_id
 * @property string|null $hmo_submission_id
 * @property string $membership_number_encrypted
 * @property string $membership_number_hash
 * @property string|null $membership_number_last4
 * @property string $member_name_encrypted
 * @property string $verification_status
 */
class HmoMembership extends Model
{
    use HasUuids;

    protected $table = 'hmo_memberships';

    protected $guarded = ['*'];

    protected $hidden = ['membership_number_encrypted', 'membership_number_hash', 'member_name_encrypted'];

    /** Sets the encrypted number, its blind index and its last four together, so they cannot drift apart. */
    public function setMembershipNumber(MembershipNumber $number): static
    {
        return $this->forceFill([
            'membership_number_encrypted' => $number->reveal(),
            'membership_number_hash' => $number->blindIndex(),
            'membership_number_last4' => $number->last4(),
        ]);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'membership_number_encrypted' => 'encrypted', 'member_name_encrypted' => 'encrypted', 'valid_from' => 'immutable_date', 'valid_until' => 'immutable_date',
            'verified_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime',
        ];
    }
}
