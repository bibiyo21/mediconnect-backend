<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person behind a submission, with the text they typed, kept when duplicate submissions collapse (proposed addition). Primary key is
 * (hmo_submission_id, user_id); query it through the submission, never by id.
 *
 * @property string $hmo_submission_id
 * @property string $user_id
 * @property string $original_input
 */
class HmoSubmissionSubmitter extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'hmo_submission_submitters';

    protected $primaryKey = 'hmo_submission_id';

    protected $keyType = 'string';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
