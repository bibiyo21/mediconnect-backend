<?php

namespace App\Modules\Accreditation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A document backing a clinic accreditation. Private storage only; approvable only once scanned clean.
 *
 * @property string $id
 */
class HmoAccreditationDocument extends Model
{
    use HasUuids;

    protected $table = 'hmo_accreditation_documents';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['approved_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
