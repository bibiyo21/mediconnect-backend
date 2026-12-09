<?php

namespace App\Modules\Accreditation\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One status change of a clinic accreditation (§12.9 approval history). Append-only: the database refuses UPDATE and DELETE.
 *
 * @property int $id
 * @property string $hmo_clinic_accreditation_id
 * @property string|null $from_status
 * @property string $to_status
 */
class HmoAccreditationEvent extends Model
{
    public $timestamps = false;

    protected $table = 'hmo_accreditation_events';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime'];
    }
}
