<?php

use App\Modules\Hmo\Models\HmoMembership;
use App\Modules\Hmo\ValueObjects\MembershipNumber;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Increment 7A-1: the HMO tables enforce the §12/§13 invariants themselves. Raw inserts on purpose (no service exists yet), run as the
 * restricted application role. Names and numbers are synthetic.
 */

/** Runs $write in a savepoint and returns the SQLSTATE it failed with (null when it succeeded). */
function hmo_rejects(callable $write): ?string
{
    try {
        DB::transaction($write);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

beforeEach(function () {
    seed_roles();
    $this->seed(SpecialtySeeder::class);
    $this->admin = (string) account(Role::Admin)->id;
    $this->location = directory_clinic();
    $this->doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $this->location);
    $this->patient = (string) PatientProfile::where('user_id', patient_account()->id)->value('id');

    $this->hmo = function (array $extra = []): string {
        $id = (string) Str::uuid7();
        DB::table('hmos')->insert([
            'id' => $id, 'canonical_name' => 'Bituin Health', 'legal_name' => 'Bituin Health Plans, Inc.', 'slug' => 'bituin-'.substr($id, -12),
            'normalized_name' => 'bituin health plans inc', 'match_key' => 'bituinhealthplans', 'created_by' => $this->admin, ...$extra,
        ]);

        return $id;
    };
    $this->submission = function (array $extra = []): string {
        $id = (string) Str::uuid7();
        DB::table('hmo_submissions')->insert([
            'id' => $id, 'submitted_name' => 'Lakandula Care', 'normalized_name' => 'lakandula care', 'match_key' => 'lakandulacare',
            'submitted_by_user_id' => $this->admin, ...$extra,
        ]);

        return $id;
    };
    $this->membership = function (array $extra = []): string {
        $id = (string) Str::uuid7();
        DB::table('hmo_memberships')->insert([
            'id' => $id, 'patient_profile_id' => $this->patient, 'membership_number_encrypted' => 'x',
            'membership_number_hash' => str_repeat('a', 64), 'member_name_encrypted' => 'cipher', ...$extra,
        ]);

        return $id;
    };
});

it('keeps merge state consistent and never makes match_key unique', function () {
    $a = ($this->hmo)();

    expect(($this->hmo)())->toBeString() // same match key: a duplicate candidate later, not an error
        ->and(hmo_rejects(fn () => ($this->hmo)(['status' => 'MERGED'])))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->hmo)(['merged_into_hmo_id' => $a])))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->hmo)(['status' => 'MERGED', 'merged_into_hmo_id' => $a, 'is_active' => true])))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->hmo)(['status' => 'MERGED', 'merged_into_hmo_id' => $a, 'is_active' => false])))->toBeNull()
        ->and(hmo_rejects(fn () => ($this->hmo)(['verification_status' => 'VERIFIED'])))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->hmo)(['verification_status' => 'VERIFIED', 'verified_by' => $this->admin, 'verified_at' => now()])))->toBeNull()
        ->and(hmo_rejects(fn () => ($this->hmo)(['organization_type' => 'BANK'])))->toBe('23514');
});

it('lets a verified alias string point at one organization only', function () {
    $a = ($this->hmo)();
    $b = ($this->hmo)();
    $alias = fn (?string $hmo, string $status) => DB::table('hmo_aliases')->insert([
        'id' => (string) Str::uuid7(), 'hmo_id' => $hmo, 'alias_name' => 'Bituin', 'normalized_alias' => 'bituin', 'alias_type' => 'BRAND',
        'verification_status' => $status,
    ]);

    expect(hmo_rejects(fn () => $alias(null, 'PENDING')))->toBeNull() // §12.3 candidate, linked to nothing
        ->and(hmo_rejects(fn () => $alias(null, 'VERIFIED')))->toBe('23514')
        ->and(hmo_rejects(fn () => $alias($a, 'VERIFIED')))->toBeNull()
        ->and(hmo_rejects(fn () => $alias($b, 'VERIFIED')))->toBe('23505')
        ->and(hmo_rejects(fn () => $alias($b, 'PENDING')))->toBeNull();
});

it('collapses open submissions by match key (scenario 7 constraint)', function () {
    $first = ($this->submission)();
    $hmo = ($this->hmo)();

    expect(hmo_rejects(fn () => ($this->submission)()))->toBe('23505');

    DB::table('hmo_submissions')->where('id', $first)->update([
        'status' => 'RESOLVED_TO_EXISTING', 'resolved_hmo_id' => $hmo, 'reviewed_by' => $this->admin, 'reviewed_at' => now(),
    ]);

    expect(hmo_rejects(fn () => ($this->submission)()))->toBeNull()
        ->and(hmo_rejects(fn () => ($this->submission)(['match_key' => 'other', 'status' => 'APPROVED_NEW', 'reviewed_by' => $this->admin, 'reviewed_at' => now()])))->toBe('23514')
        ->and(hmo_rejects(fn () => DB::table('hmo_submission_submitters')->insert(['hmo_submission_id' => $first, 'user_id' => $this->admin, 'original_input' => 'lakandula  care'])))->toBeNull()
        ->and(hmo_rejects(fn () => DB::table('hmo_submission_submitters')->insert(['hmo_submission_id' => $first, 'user_id' => $this->admin, 'original_input' => 'again'])))->toBe('23505');
});

it('requires a membership to name exactly one of an organization or a pending submission, and verifies only real organizations', function () {
    $hmo = ($this->hmo)();
    $submission = ($this->submission)();

    expect(hmo_rejects(fn () => ($this->membership)()))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->membership)(['hmo_id' => $hmo, 'hmo_submission_id' => $submission])))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->membership)(['hmo_submission_id' => $submission])))->toBeNull()
        ->and(hmo_rejects(fn () => ($this->membership)(['hmo_submission_id' => $submission, 'membership_number_hash' => str_repeat('b', 64), 'verification_status' => 'VERIFIED', 'verified_at' => now()])))->toBe('23514')
        ->and(hmo_rejects(fn () => ($this->membership)(['hmo_id' => $hmo])))->toBeNull()
        ->and(hmo_rejects(fn () => ($this->membership)(['hmo_id' => $hmo])))->toBe('23505')
        ->and(hmo_rejects(fn () => ($this->membership)(['hmo_id' => $hmo, 'membership_number_hash' => 'not-a-hash'])))->toBe('23514');
});

it('links a dependent to a principal only with a dependent relationship', function () {
    $hmo = ($this->hmo)();
    $principal = ($this->membership)(['hmo_id' => $hmo, 'relationship_to_principal' => 'SELF']);
    $dependent = fn (string $rel) => ($this->membership)([
        'hmo_id' => $hmo, 'membership_number_hash' => hash('sha256', $rel), 'principal_member_id' => $principal, 'relationship_to_principal' => $rel,
    ]);

    expect(hmo_rejects(fn () => $dependent('SELF')))->toBe('23514')
        ->and(hmo_rejects(fn () => $dependent('CHILD')))->toBeNull();
});

it('stores the membership number and member name encrypted, the number with its blind index, and never serializes them', function () {
    $hmo = ($this->hmo)();
    $membership = (new HmoMembership)->forceFill(['patient_profile_id' => $this->patient, 'hmo_id' => $hmo, 'member_name_encrypted' => 'Ana Santos'])
        ->setMembershipNumber(MembershipNumber::from('ZX-9012-3456'));
    $membership->save();

    $raw = DB::table('hmo_memberships')->where('id', $membership->id)->first();

    expect($raw->membership_number_encrypted)->not->toContain('ZX90123456')
        ->and($raw->member_name_encrypted)->not->toContain('Ana Santos')
        ->and(HmoMembership::findOrFail($membership->id)->member_name_encrypted)->toBe('Ana Santos')
        ->and($raw->membership_number_hash)->toBe(MembershipNumber::from('zx 9012 3456')->blindIndex())
        ->and($raw->membership_number_last4)->toBe('3456')
        ->and(HmoMembership::findOrFail($membership->id)->membership_number_encrypted)->toBe('ZX90123456')
        ->and(json_encode($membership->fresh()?->toArray()))->not->toContain('ZX90123456')->not->toContain($raw->membership_number_hash)->not->toContain('Ana Santos');
});

it('orders duplicate pairs and stores each pair once', function () {
    [$low, $high] = collect([($this->hmo)(), ($this->hmo)()])->sort()->values()->all();
    $pair = fn (string $s, string $c) => DB::table('hmo_duplicate_candidates')->insert([
        'id' => (string) Str::uuid7(), 'source_hmo_id' => $s, 'candidate_hmo_id' => $c, 'similarity_score' => 0.912, 'match_reason' => 'TRGM_NAME',
    ]);

    expect(hmo_rejects(fn () => $pair($high, $low)))->toBe('23514')
        ->and(hmo_rejects(fn () => $pair($low, $high)))->toBeNull()
        ->and(hmo_rejects(fn () => $pair($low, $high)))->toBe('23505');
});

it('keeps merge history and accreditation events append-only for the application role', function () {
    $a = ($this->hmo)();
    $b = ($this->hmo)();
    $history = (string) Str::uuid7();
    DB::table('hmo_merge_history')->insert([
        'id' => $history, 'source_hmo_id' => $a, 'destination_hmo_id' => $b, 'merged_by' => $this->admin, 'reason' => 'Same organization',
        'moved_counts' => '{}', 'source_snapshot' => '{}',
    ]);
    $accreditation = (string) Str::uuid7();
    DB::table('hmo_clinic_accreditations')->insert(['id' => $accreditation, 'clinic_location_id' => $this->location->id, 'hmo_id' => $b, 'effective_from' => '2026-12-01']);
    $event = DB::table('hmo_accreditation_events')->insertGetId(['hmo_clinic_accreditation_id' => $accreditation, 'to_status' => 'PENDING', 'actor_id' => $this->admin]);

    expect(hmo_rejects(fn () => DB::table('hmo_merge_history')->where('id', $history)->update(['reason' => 'changed'])))->toBe('42501')
        ->and(hmo_rejects(fn () => DB::table('hmo_merge_history')->where('id', $history)->delete()))->toBe('42501')
        ->and(hmo_rejects(fn () => DB::table('hmo_accreditation_events')->where('id', $event)->update(['to_status' => 'VERIFIED'])))->toBe('42501')
        ->and(hmo_rejects(fn () => DB::table('hmo_accreditation_events')->where('id', $event)->delete()))->toBe('42501')
        ->and(hmo_rejects(fn () => DB::table('hmo_redirects')->insert(['old_hmo_id' => $a, 'new_hmo_id' => $a, 'hmo_merge_history_id' => $history])))->toBe('23514')
        ->and(hmo_rejects(fn () => DB::table('hmo_redirects')->insert(['old_hmo_id' => $a, 'new_hmo_id' => $b, 'hmo_merge_history_id' => $history])))->toBeNull();
});

it('keeps doctor acceptance per location: online has none, in person has one, and one row per key including null plan', function () {
    $hmo = ($this->hmo)();
    $accept = fn (string $type, ?string $location) => DB::table('hmo_doctor_acceptance')->insert([
        'id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'hmo_id' => $hmo, 'clinic_location_id' => $location,
        'consultation_type' => $type, 'effective_from' => '2026-12-01',
    ]);

    expect(hmo_rejects(fn () => $accept('ONLINE', $this->location->id)))->toBe('23514')
        ->and(hmo_rejects(fn () => $accept('IN_PERSON', null)))->toBe('23514')
        ->and(hmo_rejects(fn () => $accept('IN_PERSON', $this->location->id)))->toBeNull()
        ->and(hmo_rejects(fn () => $accept('IN_PERSON', $this->location->id)))->toBe('23505')
        ->and(hmo_rejects(fn () => $accept('ONLINE', null)))->toBeNull()
        ->and(hmo_rejects(fn () => $accept('ONLINE', null)))->toBe('23505');
});

it('stores plan benefits only with a verified source and money with its currency', function () {
    $plan = (string) Str::uuid7();
    DB::table('hmo_plans')->insert(['id' => $plan, 'hmo_id' => ($this->hmo)(), 'plan_name' => 'Gold', 'plan_code' => 'G1']);
    $benefit = fn (array $extra) => DB::table('hmo_plan_benefits')->insert([
        'id' => (string) Str::uuid7(), 'hmo_plan_id' => $plan, 'benefit_type' => 'CONSULTATION', 'description' => 'Outpatient consultation',
        'source_reference' => 'Provider schedule (synthetic)', 'verified_by' => $this->admin, 'verified_at' => now(), ...$extra,
    ]);

    expect(hmo_rejects(fn () => $benefit(['limit_amount' => 150000])))->toBe('23514')
        ->and(hmo_rejects(fn () => $benefit(['limit_amount' => 150000, 'currency' => 'PHP'])))->toBeNull()
        ->and(hmo_rejects(fn () => $benefit(['source_reference' => ' '])))->toBe('23514');
});

it('refuses a second applied import of the same file from one source', function () {
    $source = (string) Str::uuid7();
    DB::table('hmo_data_sources')->insert(['id' => $source, 'name' => 'Regulator register (test)', 'source_type' => 'REGULATOR_REGISTER', 'is_authoritative' => true]);
    $batch = fn (string $status) => DB::table('hmo_import_batches')->insert([
        'id' => (string) Str::uuid7(), 'hmo_data_source_id' => $source, 'retrieved_at' => now(), 'raw_file_path' => 'hmo-imports/test.pdf',
        'raw_file_sha256' => str_repeat('c', 64), 'parser_version' => '1', 'status' => $status, 'started_by' => $this->admin,
        'applied_by' => $status === 'APPLIED' ? $this->admin : null, 'applied_at' => $status === 'APPLIED' ? now() : null,
    ]);

    expect(hmo_rejects(fn () => $batch('APPLIED')))->toBeNull()
        ->and(hmo_rejects(fn () => $batch('PARSED')))->toBeNull()
        ->and(hmo_rejects(fn () => $batch('APPLIED')))->toBe('23505');
});

it('gives appointments and walk-in entries composite RESTRICT foreign keys to the membership and its patient', function () {
    $keys = collect(DB::select("SELECT conrelid::regclass::text AS tbl, confdeltype, array_length(conkey, 1) AS cols FROM pg_constraint
        WHERE contype = 'f' AND confrelid = 'hmo_memberships'::regclass AND conrelid IN ('appointments'::regclass, 'walkin_queue_entries'::regclass)"));

    expect($keys->pluck('tbl')->sort()->values()->all())->toBe(['appointments', 'walkin_queue_entries'])
        ->and($keys->pluck('confdeltype')->unique()->all())->toBe(['r']) // RESTRICT: a later change to CASCADE fails here
        ->and($keys->pluck('cols')->unique()->all())->toBe([2]);
});

it('keeps every key to a membership RESTRICT, including the principal link', function () {
    $restrict = collect(DB::select("SELECT confdeltype FROM pg_constraint WHERE contype = 'f' AND confrelid = 'hmo_memberships'::regclass"))->pluck('confdeltype');

    expect($restrict)->not->toBeEmpty()->and($restrict->unique()->all())->toBe(['r']);
});
