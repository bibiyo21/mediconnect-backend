<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One staged row of an import batch. Nothing reaches hmos without an administrator approving it.
 *
 * @property string $id
 */
class HmoImportRecord extends Model
{
    use HasUuids;

    protected $table = 'hmo_import_records';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['row_number' => 'integer', 'raw_data' => 'array', 'validation_errors' => 'array', 'reviewed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
