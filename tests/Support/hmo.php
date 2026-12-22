<?php

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * HMO fixtures for 7A-3 (synthetic organizations and numbers only). Rows go in with the same normalization the service uses, so a test
 * matches the way production data would.
 */

/** An ACTIVE, VERIFIED organization (override columns in $extra). Returns its id. */
function hmo_org(string $name = 'Bituin Health Plans', array $extra = [], ?string $legal = null): string
{
    $n = app(HmoNameNormalizer::class)->normalize($name);
    $by = (string) ($extra['created_by'] ?? account(Role::Admin)->id);
    $id = (string) Str::uuid7();
    $verified = ($extra['verification_status'] ?? 'VERIFIED') === 'VERIFIED';
    DB::table('hmos')->insert([
        'id' => $id, 'canonical_name' => $name, 'legal_name' => $legal ?? $name, 'slug' => Str::slug($name).'-'.substr($id, -8),
        'normalized_name' => $n->normalizedName, 'match_key' => $n->matchKey, 'source_reference' => 'Synthetic test register',
        'verification_status' => 'VERIFIED', 'verified_at' => now(), 'verified_by' => $by, 'created_by' => $by,
        ...$extra, ...($verified ? [] : ['verified_at' => null, 'verified_by' => null]),
    ]);

    return $id;
}

function hmo_alias(string $hmoId, string $name, string $status = 'VERIFIED'): string
{
    $id = (string) Str::uuid7();
    DB::table('hmo_aliases')->insert([
        'id' => $id, 'hmo_id' => $hmoId, 'alias_name' => $name, 'normalized_alias' => app(HmoNameNormalizer::class)->normalize($name)->normalizedName,
        'alias_type' => 'BRAND', 'verification_status' => $status,
    ]);

    return $id;
}

/** A membership saved by a patient, under an organization or a pending submission. The number is synthetic. */
function hmo_membership(string $patientProfileId, ?string $hmoId, ?string $submissionId = null, string $hash = 'a'): string
{
    $id = (string) Str::uuid7();
    DB::table('hmo_memberships')->insert([
        'id' => $id, 'patient_profile_id' => $patientProfileId, 'hmo_id' => $hmoId, 'hmo_submission_id' => $submissionId,
        'membership_number_encrypted' => 'cipher', 'membership_number_hash' => str_repeat($hash, 64), 'member_name_encrypted' => 'cipher',
    ]);

    return $id;
}

function hmo_patient(): array
{
    $user = patient_account();

    return [$user, signed_in($user), (string) PatientProfile::where('user_id', $user->id)->value('id')];
}

/** A call to the HMO API with a fresh Idempotency-Key unless one is given. */
function hmo_call(string $method, string $path, array $headers, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$path, $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}
