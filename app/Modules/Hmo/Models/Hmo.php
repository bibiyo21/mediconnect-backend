<?php

namespace App\Modules\Hmo\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A canonical HMO organization (§12.1). Brand and legal names are separate; a merged row stays (status MERGED) and names where it went.
 *
 * @property string $id
 * @property CarbonImmutable|null $source_date
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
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
