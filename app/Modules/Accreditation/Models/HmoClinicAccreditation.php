<?php

namespace App\Modules\Accreditation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A clinic location's accreditation with an HMO (§12.9), effective-dated, with documents and an append-only approval history.
 *
 * @property string $id
 */
class HmoClinicAccreditation extends Model
{
    use HasUuids;

    protected $table = 'hmo_clinic_accreditations';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date', 'effective_until' => 'immutable_date', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
