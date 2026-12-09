<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A plan of an organization (§12.6). Only facts from a verified source are stored.
 *
 * @property string $id
 */
class HmoPlan extends Model
{
    use HasUuids;

    protected $table = 'hmo_plans';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date', 'effective_until' => 'immutable_date', 'consultation_limit' => 'integer', 'loa_required' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
