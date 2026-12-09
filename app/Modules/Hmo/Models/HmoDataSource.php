<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Where HMO data comes from (architecture.md §11.1), for example the Insurance Commission register.
 *
 * @property string $id
 */
class HmoDataSource extends Model
{
    use HasUuids;

    protected $table = 'hmo_data_sources';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_authoritative' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
