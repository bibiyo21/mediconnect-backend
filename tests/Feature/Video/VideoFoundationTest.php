<?php

use App\Modules\Video\Contracts\VideoProviderInterface;
use App\Modules\Video\DTOs\CreateRoomData;
use App\Modules\Video\DTOs\ParticipantData;
use App\Modules\Video\DTOs\WebhookPayload;
use App\Modules\Video\Exceptions\InvalidVideoSignature;
use App\Modules\Video\Exceptions\VideoUnavailable;
use App\Modules\Video\Gateways\DisabledVideoProvider;
use App\Modules\Video\Gateways\FakeVideoProvider;
use Carbon\CarbonImmutable;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/* Increment 8-1: the provider interface, the fake that cannot run in production, the video tables and the link from consultations. */

function fake_video(): FakeVideoProvider
{
    $provider = app(VideoProviderInterface::class);
    expect($provider)->toBeInstanceOf(FakeVideoProvider::class);

    return $provider;
}

function room_data(): CreateRoomData
{
    return CreateRoomData::open(CarbonImmutable::now(), CarbonImmutable::now()->addHour());
}

it('cannot run the fake in production, and offers no video there', function () {
    $this->app['env'] = 'production';

    expect(fn () => new FakeVideoProvider('x', 300))->toThrow(LogicException::class)
        ->and(app(VideoProviderInterface::class))->toBeInstanceOf(DisabledVideoProvider::class)
        ->and(fn () => app(VideoProviderInterface::class)->createRoom(room_data()))->toThrow(VideoUnavailable::class);
});

it('offers no video when another driver is configured, and no video route exists yet', function () {
    config(['video.driver' => 'something']);

    expect(app(VideoProviderInterface::class))->toBeInstanceOf(DisabledVideoProvider::class)
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'video')))->toBeEmpty();
});

it('gives a short token for one person in one room, and none after removal, the end or closing', function () {
    $provider = fake_video();
    $data = room_data();
    $room = $provider->createRoom($data);
    expect($provider->createRoom($data))->toEqual($room);
    $person = fn (string $id, int $minutes = 5) => new ParticipantData($id, 'PATIENT', CarbonImmutable::now()->addMinutes($minutes));

    $token = $provider->generateParticipantToken($room, $person('p1'));
    $long = $provider->generateParticipantToken($room, $person('p2', 600));
    expect($long->expiresAt->getTimestamp())->toBe($data->closesAt->getTimestamp())
        ->and($provider->connect($token->token))->toBeTrue()
        ->and($provider->connect($token->token.'x'))->toBeFalse()
        ->and($provider->getSessionStatus($room)->participantIds)->toBe(['p1']);

    $provider->revokeParticipantAccess($room, 'p1');
    expect($provider->connect($token->token))->toBeFalse()
        ->and($provider->getSessionStatus($room)->participantIds)->toBe([])
        ->and(fn () => $provider->generateParticipantToken($room, $person('p1')))->toThrow(VideoUnavailable::class);

    $provider->endRoom($room);
    $provider->endRoom($room);
    expect($provider->getSessionStatus($room)->ended)->toBeTrue()
        ->and($provider->connect($long->token))->toBeFalse()
        ->and(fn () => $provider->generateParticipantToken($room, $person('p3')))->toThrow(VideoUnavailable::class);
});

it('reads an event only with a good, fresh signature', function () {
    $this->freezeSecond(); // the event's time is compared with a later reading of the clock
    $provider = fake_video();
    [$body, $headers] = $provider->webhook('evt_1', 'participant.joined', 'fake_room_a', 'p1', 'sess_1');
    $event = $provider->handleWebhook(new WebhookPayload($body, $headers));

    expect($event)->eventId->toBe('evt_1')->participantId->toBe('p1')->providerSessionId->toBe('sess_1')
        ->and($event->occurredAt->getTimestamp())->toBe(CarbonImmutable::now()->getTimestamp())
        ->and(fn () => $provider->handleWebhook(new WebhookPayload($body.' ', $headers)))->toThrow(InvalidVideoSignature::class)
        ->and(fn () => $provider->handleWebhook(new WebhookPayload($body, [])))->toThrow(InvalidVideoSignature::class);
    $this->travel(6)->minutes();
    expect(fn () => $provider->handleWebhook(new WebhookPayload($body, $headers)))->toThrow(InvalidVideoSignature::class);
});

it('links a consultation only to its own room, never records, and leaves walk-ins without one', function () {
    seed_roles();
    $this->seed(SpecialtySeeder::class);
    fake_messages();
    pin_walkin_clock();
    $world = walkin_world();
    $consultation = function (int $minutes) use ($world): string {
        wi_appointment($world, CarbonImmutable::now()->addMinutes($minutes), CarbonImmutable::now()->addMinutes($minutes + 20), location: null);
        $appointment = DB::table('appointments')->latest('starts_at')->first();
        $id = (string) Str::uuid7();
        DB::table('consultations')->insert(['id' => $id, 'appointment_id' => $appointment->id, 'doctor_profile_id' => $appointment->doctor_profile_id, 'patient_profile_id' => $appointment->patient_profile_id, 'consultation_type' => 'ONLINE', 'status' => 'SCHEDULED']);

        return $id;
    };
    [$first, $second] = [$consultation(60), $consultation(120)];
    $room = (string) Str::uuid7();
    $insert = fn (array $extra) => DB::table('video_rooms')->insert(['id' => (string) Str::uuid7(), 'consultation_id' => $second, 'provider' => 'fake', 'provider_room_id' => 'r2', 'opens_at' => now(), 'closes_at' => now()->addHour(), ...$extra]);
    $insert(['id' => $room, 'consultation_id' => $first, 'provider_room_id' => 'r1']);
    $refused = fn (Closure $write) => expect(fn () => DB::transaction($write))->toThrow(QueryException::class);

    DB::table('consultations')->where('id', $first)->update(['video_room_id' => $room]);
    $refused(fn () => DB::table('consultations')->where('id', $second)->update(['video_room_id' => $room]));
    $refused(fn () => DB::table('consultations')->where('id', $second)->update(['video_room_id' => (string) Str::uuid7()]));
    $refused(fn () => $insert(['recording_enabled' => true]));
    $refused(fn () => $insert(['consultation_id' => $first]));
    $refused(fn () => $insert(['provider_room_id' => 'r1']));
    $refused(fn () => $insert(['status' => 'ENDED']));
    $refused(fn () => DB::table('video_participants')->insert(['id' => (string) Str::uuid7(), 'video_room_id' => $room, 'user_id' => $world['doctor']->user_id, 'role' => 'CLINIC_STAFF']));
});

it('names a room in one place: random, long, and different every time', function () {
    [$first, $second] = [room_data()->name, room_data()->name];

    expect($first)->toMatch('/^[a-z0-9]{32}$/')->not->toBe($second)
        ->and((new ReflectionClass(CreateRoomData::class))->getConstructor()?->isPrivate())->toBeTrue();
});
