<?php

namespace App\Modules\Hmo\Console;

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The §12.3 brand names as candidate aliases: PENDING and linked to no organization, so nothing matches on them until an administrator
 * verifies the legal relationship. Safe to run again: a name that already exists as an alias is skipped.
 */
final class SeedHmoAliasCandidates extends Command
{
    private const NAMES = ['Intellicare', 'Intelli Care', 'Asalus', 'iCare', 'Insular Health Care', 'PhilCare', 'PhilhealthCare', 'Maxicare', 'Maxi Care', 'MediCard', 'Medicard', 'Avega', 'Pacific Cross', 'EastWest Healthcare', 'Kaiser'];

    protected $signature = 'hmo:seed-alias-candidates';

    protected $description = 'Add the specification §12.3 brand names as unlinked, unverified alias candidates';

    public function handle(HmoNameNormalizer $normalizer): int
    {
        $added = DB::transaction(function () use ($normalizer): int {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('hmo-alias-candidates', 0))");
            $added = 0;
            foreach (self::NAMES as $name) {
                $normalized = $normalizer->normalize($name)->normalizedName;
                if (DB::table('hmo_aliases')->where('normalized_alias', $normalized)->exists()) {
                    continue;
                }
                DB::table('hmo_aliases')->insert([
                    'id' => (string) Str::uuid7(), 'alias_name' => $name, 'normalized_alias' => $normalized, 'alias_type' => 'BRAND', 'verification_status' => 'PENDING',
                    'source_reference' => 'Specification §12.3 candidate list (unverified)', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $added++;
            }

            return $added;
        });
        $this->info("Added {$added} alias candidate(s).");

        return self::SUCCESS;
    }
}
