<?php

namespace App\Modules\Hmo\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Where a merged organization's id now resolves (proposed addition, §13.7). Chains are flattened on each merge, so new_hmo_id is always
 * a live organization.
 *
 * @property string $old_hmo_id
 * @property string $new_hmo_id
 * @property string $hmo_merge_history_id
 */
class HmoRedirect extends Model
{
    public $incrementing = false;

    protected $table = 'hmo_redirects';

    protected $primaryKey = 'old_hmo_id';

    protected $keyType = 'string';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
