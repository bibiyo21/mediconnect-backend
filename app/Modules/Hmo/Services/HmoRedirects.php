<?php

namespace App\Modules\Hmo\Services;

use Illuminate\Support\Facades\DB;

/** Resolves an organization id that was merged away to the organization it became (§13.7). Chains are flattened on every merge, so one lookup is enough. */
final class HmoRedirects
{
    /** @return array{id: string, redirected_from: string|null} */
    public function resolve(string $id): array
    {
        $to = DB::table('hmo_redirects')->where('old_hmo_id', $id)->value('new_hmo_id');

        return $to === null ? ['id' => $id, 'redirected_from' => null] : ['id' => (string) $to, 'redirected_from' => $id];
    }

    /** @return list<string> the organization the id stands for, then every organization merged into it */
    public function group(string $id): array
    {
        $to = $this->resolve($id)['id'];

        return array_values([$to, ...DB::table('hmo_redirects')->where('new_hmo_id', $to)->pluck('old_hmo_id')->map(fn ($old) => (string) $old)->all()]);
    }
}
