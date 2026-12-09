<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A canonical HMO organization (§12.1). Brand and legal names are separate; a merged row stays (status MERGED) and names where it went.
 *
 * @property string $id
 */
class Hmo extends Model
{
    use HasUuids;

    protected $table = 'hmos';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['source_date' => 'immutable_date', 'verified_at' => 'immutable_datetime', 'is_active' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
