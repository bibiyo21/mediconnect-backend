<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A name a patient typed that matched no organization (§13.5). One open submission per match key; later submitters are attached to it.
 *
 * @property string $id
 */
class HmoSubmission extends Model
{
    use HasUuids;

    protected $table = 'hmo_submissions';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['submitter_count' => 'integer', 'reviewed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
