<?php

namespace App\Modules\Video\Providers;

use App\Modules\Video\Contracts\VideoProviderInterface;
use App\Modules\Video\Contracts\VideoRooms;
use App\Modules\Video\Gateways\DisabledVideoProvider;
use App\Modules\Video\Gateways\FakeVideoProvider;
use App\Modules\Video\Services\VideoRoomRecords;
use Illuminate\Support\ServiceProvider;

/** Video (increments 8-1, 8-2). No real provider yet (D-06): the fake adapter in local and testing, otherwise disabled. No routes. */
final class VideoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(VideoRooms::class, VideoRoomRecords::class);
        $this->app->bind(VideoProviderInterface::class, function () {
            if (config('video.driver') !== 'fake' || ! $this->app->environment('local', 'testing')) {
                return new DisabledVideoProvider;
            }

            return new FakeVideoProvider(hash_hmac('sha256', 'fake-video', (string) config('app.key')), (int) config('video.webhook_tolerance_seconds'));
        });
    }
}
