<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Another name for an organization (§12.5). A candidate alias may point at nothing until an administrator links it; only a verified alias is used for exact matching.
 *
 * @property string $id
 */
class HmoAlias extends Model
{
    use HasUuids;

    protected $table = 'hmo_aliases';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
