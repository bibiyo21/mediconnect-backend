<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One merge of an organization into another (§13.7). Append-only: the database refuses UPDATE and DELETE.
 *
 * @property string $id
 */
class HmoMergeHistory extends Model
{
    use HasUuids;

    protected $table = 'hmo_merge_history';

    protected $guarded = ['*'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['moved_counts' => 'array', 'source_snapshot' => 'array', 'merged_at' => 'immutable_datetime'];
    }
}
