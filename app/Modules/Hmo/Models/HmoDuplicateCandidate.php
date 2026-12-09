<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A possible duplicate pair (§13.6), stored once with source_hmo_id < candidate_hmo_id. Never merged automatically (§13.4).
 *
 * @property string $id
 */
class HmoDuplicateCandidate extends Model
{
    use HasUuids;

    protected $table = 'hmo_duplicate_candidates';

    protected $guarded = ['*'];

    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['similarity_score' => 'decimal:3', 'reviewed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
