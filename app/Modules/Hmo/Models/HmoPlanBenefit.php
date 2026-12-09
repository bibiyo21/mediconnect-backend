<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A benefit of a plan, stored only with its verified source (§12.6). limit_amount is minor units of currency (D-18).
 *
 * @property string $id
 */
class HmoPlanBenefit extends Model
{
    use HasUuids;

    protected $table = 'hmo_plan_benefits';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['limit_amount' => 'integer', 'limit_count' => 'integer', 'verified_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
