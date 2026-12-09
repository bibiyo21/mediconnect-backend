<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One import run of a data source: the stored raw file, its checksum and the publication date as the source states it.
 *
 * @property string $id
 */
class HmoImportBatch extends Model
{
    use HasUuids;

    protected $table = 'hmo_import_batches';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['retrieved_at' => 'immutable_datetime', 'source_publication_date' => 'immutable_date', 'counts' => 'array', 'applied_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
