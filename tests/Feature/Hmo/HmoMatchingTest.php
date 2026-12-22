<?php

use App\Modules\Hmo\Services\HmoMatcher;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;

/* Matching levels 1 to 5 (§13.2 to §13.4) and the thresholds of config/hmo.php against the synthetic labelled set. */

beforeEach(fn () => $this->seed(RbacSeeder::class));

function labelled_pairs(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/Hmo/labelled-names.json')), true)['pairs'];
}

it('keeps the labelled set: same key is exact, a misspelling is offered, a different organization is never strong', function () {
    foreach (labelled_pairs() as $pair) {
        $id = hmo_org($pair['a']);
        $result = app(HmoMatcher::class)->match($pair['b']);
        $label = "{$pair['a']} / {$pair['b']}";
        $bands = array_map(fn ($c) => $c->band, $result->candidates);

        if ($pair['key_equal']) {
            expect($result->exact)->toBeTrue($label)->and($result->candidates[0]->hmoId)->toBe($id, $label);
        } elseif (! $pair['same_organization']) {
            expect($result->exact)->toBeFalse($label)->and($bands)->not->toContain('STRONG', 'EXACT');
        } elseif (str_contains($pair['note'], 'misspelling')) {
            expect($result->exact)->toBeFalse($label)->and($result->candidates[0]->hmoId ?? null)->toBe($id, $label)->and($bands[0])->toBeIn(['POSSIBLE', 'STRONG'], $label);
        }
        DB::table('hmos')->where('id', $id)->delete();
    }
});

it('runs the deterministic levels in order: canonical or legal name, verified alias, normalized key', function () {
    $id = hmo_org('Lakandula Care', [], 'Lakandula Care Corporation');
    hmo_alias($id, 'LakanCare');
    $match = fn (string $in) => app(HmoMatcher::class)->match($in);

    expect($match(' lakandula care corporation ')->candidates[0])->level->toBe(1)->reason->toBe('canonical_name')
        ->and($match('LakanCare')->candidates[0])->level->toBe(2)->band->toBe('EXACT')
        ->and($match('Lakandula-Care, Inc.')->candidates[0])->level->toBe(3)->hmoId->toBe($id)
        ->and($match('Zzyzx Quorum')->candidates)->toBe([]);
});

it('asks for confirmation when two organizations share a name key, and never merges them', function () {
    hmo_org('Sinag Care Inc');
    hmo_org('Sinag Care Corp');
    $result = app(HmoMatcher::class)->match('Sinag Care');

    expect($result->exact)->toBeFalse()->and($result->candidates)->toHaveCount(2)->and($result->candidates[0]->band)->toBe('STRONG')
        ->and(DB::table('hmos')->where('status', 'ACTIVE')->count())->toBe(2);
});

it('offers only active, verified organizations and only verified aliases (D-29)', function () {
    hmo_org('Tala Health Plans', ['verification_status' => 'UNVERIFIED']);
    hmo_org('Ayos Medical', ['status' => 'INACTIVE', 'is_active' => false]);
    hmo_alias(hmo_org('Liwayway Health'), 'Morning Card', 'PENDING');

    foreach (['Tala Health Plans', 'Ayos Medical', 'Morning Card'] as $input) {
        expect(app(HmoMatcher::class)->match($input)->candidates)->toBe([], $input);
    }
});

it('answers POST /hmos/match with an outcome and stores nothing', function () {
    hmo_org('Bituin Health Plans');
    [, $headers] = hmo_patient();

    hmo_call('POST', 'hmos/match', $headers, ['input' => 'Bituin Health Plans Inc'])->assertOk()->assertJsonPath('data.outcome', 'EXACT');
    hmo_call('POST', 'hmos/match', $headers, ['input' => 'Bituin Helth Plans'])->assertOk()->assertJsonPath('data.outcome', 'CANDIDATES');
    hmo_call('POST', 'hmos/match', $headers, ['input' => 'Zzyzx Quorum'])->assertOk()->assertJsonPath('data.outcome', 'NO_MATCH');
    hmo_call('POST', 'hmos/match', $headers, ['input' => '---'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    hmo_call('POST', 'hmos/match', [], ['input' => 'Bituin'])->assertStatus(401);
    expect(DB::table('hmo_submissions')->count())->toBe(0);
});
