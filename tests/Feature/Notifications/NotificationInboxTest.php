<?php

use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * 6M-6: the signed-in user's own inbox. Own records only, paging, unread count, idempotent read, retention.
 */

beforeEach(function () {
    seed_roles();
    fake_messages();
    Queue::fake();
    $this->patient = patient_account();
    $this->headers = signed_in($this->patient);
});

function inbox_notice(User $user, array $data = []): string
{
    return app(SendsNotifications::class)->notify($user->id, 'walkins.cancelled', 'Your walk-in queue entry was cancelled', 'Open the app for details.', $data);
}

it('lists only my notifications, newest first, with the unread count and identifiers only', function () {
    $first = inbox_notice($this->patient, ['entry_id' => 'e-1', 'push_title' => 'T', 'push_body' => 'B']);
    $this->travel(1)->minutes();
    $second = inbox_notice($this->patient);
    inbox_notice(patient_account());

    $response = $this->getJson('/api/v1/notifications', $this->headers)->assertOk()
        ->assertJsonPath('meta.unread_count', 2)->assertJsonPath('meta.next_cursor', null);

    expect(array_column($response->json('data'), 'id'))->toBe([$second, $first])
        ->and($response->json('data.1.data'))->toBe(['entry_id' => 'e-1'])
        ->and($response->json('data.1.title'))->toBe('Your walk-in queue entry was cancelled')
        ->and($response->json('data.1.read_at'))->toBeNull();
    expect($response->getContent())->toContain('"data":{}');
});

it('pages by cursor without repeating or losing a row made in the same second', function () {
    $ids = array_map(fn () => inbox_notice($this->patient), range(1, 23));

    $one = $this->getJson('/api/v1/notifications', $this->headers)->assertOk();
    $two = $this->getJson('/api/v1/notifications?cursor='.$one->json('meta.next_cursor'), $this->headers)->assertOk();

    expect($one->json('data'))->toHaveCount(20)->and($two->json('data'))->toHaveCount(3)->and($two->json('meta.next_cursor'))->toBeNull();
    $seen = array_merge(array_column($one->json('data'), 'id'), array_column($two->json('data'), 'id'));
    sort($seen);
    sort($ids);
    expect($seen)->toBe($ids);
});

it('refuses a made-up cursor', function (string $cursor) {
    $this->getJson('/api/v1/notifications?cursor='.$cursor, $this->headers)->assertStatus(422);
})->with([
    'junk' => 'abc',
    'no id' => base64_encode('{"created_at":"2026-01-01 00:00:00+00"}'),
    'bad id' => base64_encode('{"created_at":"2026-01-01 00:00:00+00","id":"x","_pointsToNextItems":true}'),
]);

it('marks one read once, filters unread, and marks all read', function () {
    $first = inbox_notice($this->patient);
    $second = inbox_notice($this->patient);

    $this->postJson("/api/v1/notifications/{$first}/read", [], $this->headers)->assertOk()->assertJsonPath('meta.unread_count', 1);
    $readAt = DB::table('notifications')->where('id', $first)->value('read_at');
    $this->travel(1)->hours();
    fresh_session();
    $this->headers = signed_in($this->patient);
    $this->postJson("/api/v1/notifications/{$first}/read", [], $this->headers)->assertOk();
    expect(DB::table('notifications')->where('id', $first)->value('read_at'))->toBe($readAt);

    expect(array_column($this->getJson('/api/v1/notifications?filter[unread]=true', $this->headers)->assertOk()->json('data'), 'id'))->toBe([$second]);

    $this->postJson('/api/v1/notifications/read-all', [], $this->headers)->assertOk()->assertJsonPath('data.unread_count', 0);
    $this->postJson('/api/v1/notifications/read-all', [], $this->headers)->assertOk()->assertJsonPath('data.unread_count', 0);
});

it("cannot read or mark another user's notification", function () {
    $other = patient_account();
    $theirs = inbox_notice($other);

    $this->postJson("/api/v1/notifications/{$theirs}/read", [], $this->headers)->assertNotFound();
    $this->postJson('/api/v1/notifications/read-all', [], $this->headers)->assertOk();

    expect(DB::table('notifications')->where('id', $theirs)->value('read_at'))->toBeNull();
});

it('needs a signed-in user', function () {
    fresh_session();
    $this->getJson('/api/v1/notifications')->assertUnauthorized();
    $this->postJson('/api/v1/notifications/read-all')->assertUnauthorized();
    $this->postJson('/api/v1/notifications/device-tokens', ['provider' => 'FCM', 'token' => 'fcm-token-1'])->assertUnauthorized();
});

it('limits how fast the inbox is polled', function () {
    foreach (range(1, 120) as $_) {
        $this->getJson('/api/v1/notifications', $this->headers)->assertOk();
    }

    $this->getJson('/api/v1/notifications', $this->headers)->assertStatus(429);
});

it('deletes notifications and their deliveries after the retention period, and no sooner', function () {
    $old = inbox_notice($this->patient);
    DB::table('notifications')->where('id', $old)->update(['created_at' => now()->subDays(366)]);
    $kept = inbox_notice($this->patient);
    DB::table('notifications')->where('id', $kept)->update(['created_at' => now()->subDays(364)]);

    $this->artisan('notifications:purge')->assertSuccessful();

    expect(DB::table('notifications')->pluck('id')->all())->toBe([$kept])
        ->and(DB::table('notification_deliveries')->where('notification_id', $old)->count())->toBe(0);
});
