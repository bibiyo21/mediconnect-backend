<?php

use App\Modules\Discovery\Jobs\IndexHmoSearchDocument;
use App\Modules\Discovery\Services\SearchCollections;
use App\Modules\Discovery\Services\SearchIndexer;
use App\Shared\Contracts\SearchEngine;
use Database\Seeders\RbacSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/* 7A-5: the `hmos` index and public autocomplete. Only active, verified organizations and verified aliases, ever (D-29). */

beforeEach(function () {
    $this->seed(RbacSeeder::class);
    $this->engine = app(SearchEngine::class);
});

function hmo_docs(): array
{
    return app(SearchEngine::class)->documents('mc_test_hmos');
}

function hmo_suggest(string $q): array
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/search/hmos?q='.urlencode($q))->assertOk()->json('data');
}

it('indexes on create, verify, alias and retire, from the outbox', function () {
    [, $admin] = admin_session();
    $id = hmo_call('POST', 'admin/hmos', $admin, ['canonical_name' => 'Tala Health Plans'])->assertStatus(201)->json('data.id');
    expect(hmo_docs())->toBe([])->and(hmo_suggest('tala'))->toBe([]); // unverified

    hmo_call('PATCH', "admin/hmos/{$id}", $admin, ['verification_status' => 'VERIFIED', 'source_reference' => 'Synthetic test register'])->assertOk();
    hmo_call('POST', "admin/hmos/{$id}/aliases", $admin, ['alias_name' => 'Bituin Sample', 'alias_type' => 'BRAND'])->assertStatus(201);
    hmo_alias($id, 'Pending Nickname', 'PENDING');

    expect(hmo_docs()[$id]['aliases'])->toBe(['Bituin Sample'])
        ->and(array_keys(hmo_docs()[$id]))->toEqualCanonicalizing(['id', 'hmo_id', 'name', 'legal_name', 'aliases', 'updated_at'])
        ->and(hmo_suggest('bituin'))->toBe([['id' => $id, 'name' => 'Tala Health Plans', 'organization_type' => 'HMO', 'regulator_not_listed' => false]])
        ->and(hmo_suggest('nickname'))->toBe([])
        ->and(DB::table('outbox_events')->where('event_type', 'hmos.directory_changed')->where('aggregate_id', $id)->count())->toBe(3);

    hmo_call('PATCH', "admin/hmos/{$id}", $admin, ['status' => 'INACTIVE'])->assertOk();

    expect(hmo_docs())->toBe([])->and(hmo_suggest('tala'))->toBe([]);
});

it('moves the old name to the destination on merge', function () {
    [, $admin] = admin_session();
    $old = hmo_org('Kalinaw Sample Care');
    $new = hmo_org('Liwayway Sample Plans');
    IndexHmoSearchDocument::dispatchSync($old);
    IndexHmoSearchDocument::dispatchSync($new);

    hmo_call('POST', "admin/hmos/{$old}/merge", $admin, ['destination_hmo_id' => $new, 'reason' => 'Same organization under an old brand'])->assertOk();

    expect(array_keys(hmo_docs()))->toBe([$new])
        ->and(array_column(hmo_suggest('kalinaw'), 'id'))->toBe([$new]);
});

it('never shows an organization that stopped being public, even from a stale document', function () {
    $id = hmo_org('Sinag Care');
    IndexHmoSearchDocument::dispatchSync($id);
    DB::table('hmos')->where('id', $id)->update(['verification_status' => 'REJECTED', 'verified_at' => null, 'verified_by' => null]); // no event

    expect(hmo_docs())->toHaveCount(1)->and(hmo_suggest('sinag'))->toBe([]);
});

it('falls back to PostgreSQL, matching aliases, and says so', function () {
    $id = hmo_org('Lakandula Care');
    hmo_alias($id, 'LKC');
    hmo_org('Lakandula Unverified', ['verification_status' => 'UNVERIFIED']);
    $this->engine->down = true;

    $this->getJson('/api/v1/search/hmos?q=lakan')->assertOk()->assertJsonPath('meta.degraded', true)->assertJsonCount(1, 'data');
    expect(array_column(hmo_suggest('lkc'), 'id'))->toBe([$id])
        ->and(hmo_suggest('100%'))->toBe([]);
});

it('rebuilds the collection from PostgreSQL with only public organizations', function () {
    $id = hmo_org('Malaya Health');
    hmo_org('Hidden Health', ['verification_status' => 'UNVERIFIED']);
    app(SearchCollections::class)->install();

    $this->artisan('search:rebuild', ['collection' => 'hmos'])->assertSuccessful();

    expect(array_keys(hmo_docs()))->toBe([$id]);
});

it('validates the query', function () {
    $this->getJson('/api/v1/search/hmos?limit=21')->assertStatus(422);
    $this->getJson('/api/v1/search/hmos?q='.str_repeat('a', 101))->assertStatus(422);
});

it('finds by prefix, typo and alias on the real engine', function () {
    $engine = live_engine() ?? $this->markTestSkipped('Typesense is not reachable');
    $this->app->instance(SearchEngine::class, $engine);
    SearchIndexer::forgetInstalled();
    $id = hmo_org('Malaya Sample Health');
    hmo_alias($id, 'MSH Card');

    $this->artisan('search:rebuild', ['collection' => 'hmos'])->assertSuccessful();

    foreach (['mala', 'malya', 'msh', ''] as $q) {
        expect(array_column(hmo_suggest($q), 'id'))->toBe([$id]);
    }
    $this->getJson('/api/v1/search/hmos?q=mala')->assertJsonPath('meta.degraded', false);
});

it('gives a signed-in patient verified suggestions plus only their own pending names', function () {
    [, $patient] = hmo_patient();
    [, $other] = hmo_patient();
    $id = hmo_org('Kalinaw Sample Care');
    IndexHmoSearchDocument::dispatchSync($id);
    hmo_call('POST', 'hmos/submissions', $patient, ['input' => 'Unlisted Sample Care'])->assertStatus(201);
    hmo_call('POST', 'hmos/submissions', $other, ['input' => 'Secret Sample Plans'])->assertStatus(201);

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/hmos/search?q=sample')->assertStatus(401);
    hmo_call('GET', 'hmos/search?q=sample', $patient)->assertOk()->assertJsonPath('data.hmos.0.id', $id)
        ->assertJsonCount(1, 'data.pending_submissions')->assertJsonPath('data.pending_submissions.0.submitted_name', 'Unlisted Sample Care');
});

it('rebuilds the HMO index every night, like the other search collections (review-book2 A-4)', function () {
    $scheduled = collect(app(Schedule::class)->events())
        ->mapWithKeys(fn (Event $e) => [(string) preg_replace('/^.* search:rebuild /', '', (string) $e->command) => $e->expression]);

    expect($scheduled->get('hmos'))->toBe('20 3 * * *');
});
