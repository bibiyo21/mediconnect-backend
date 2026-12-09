<?php

namespace App\Modules\Accreditation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A doctor's acceptance of an HMO (§12.8), per plan (null = all), location (null = online) and consultation type. Public responses show only verified, in-date rows (D-29).
 *
 * @property string $id
 */
class HmoDoctorAcceptance extends Model
{
    use HasUuids;

    protected $table = 'hmo_doctor_acceptance';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date', 'effective_until' => 'immutable_date', 'loa_required' => 'boolean', 'verified_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
