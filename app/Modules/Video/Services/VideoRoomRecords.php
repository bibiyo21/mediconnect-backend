<?php

namespace App\Modules\Video\Services;

use App\Modules\Video\Contracts\VideoProviderInterface;
use App\Modules\Video\Contracts\VideoRooms;
use App\Modules\Video\DTOs\CreateRoomData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VideoRoomRecords implements VideoRooms
{
    public function __construct(private readonly VideoProviderInterface $provider) {}

    public function open(string $consultationId, CarbonImmutable $opensAt, CarbonImmutable $closesAt): string
    {
        $data = CreateRoomData::open($opensAt, $closesAt);
        $id = (string) Str::uuid7();
        DB::table('video_rooms')->insert([
            'id' => $id, 'consultation_id' => $consultationId, 'provider' => $this->provider->key(), 'provider_room_id' => $data->name,
            'status' => 'CREATED', 'opens_at' => $data->opensAt->utc(), 'closes_at' => $data->closesAt->utc(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function reschedule(string $consultationId, CarbonImmutable $opensAt, CarbonImmutable $closesAt): void
    {
        DB::table('video_rooms')->where('consultation_id', $consultationId)->where('status', '<>', 'ENDED')
            ->update(['opens_at' => $opensAt->utc(), 'closes_at' => $closesAt->utc(), 'updated_at' => now()]);
    }

    public function end(string $consultationId): void
    {
        DB::table('video_rooms')->where('consultation_id', $consultationId)->where('status', '<>', 'ENDED')
            ->update(['status' => 'ENDED', 'ended_at' => now(), 'updated_at' => now()]);
    }
}
